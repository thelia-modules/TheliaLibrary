<?php

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace TheliaLibrary\Service;

use Imagine\Exception\InvalidArgumentException as ImagineInvalidArgumentException;
use Imagine\Exception\OutOfBoundsException as ImagineOutOfBoundsException;
use Imagine\Gd\Imagine;
use Imagine\Gmagick\Imagine as GmagickImagine;
use Imagine\Image\Box;
use Imagine\Image\ImageInterface;
use Imagine\Image\Palette\RGB;
use Imagine\Image\Point;
use Imagine\Imagick\Imagine as ImagickImagine;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\Service\ResetInterface;
use Thelia\Domain\Media\Enum\ImageFormat;
use Thelia\Domain\Media\Service\ImageFormatPolicy;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductImageQuery;
use TheliaLibrary\Model\LibraryImage;
use TheliaLibrary\Model\LibraryImageQuery;
use TheliaLibrary\TheliaLibrary;
use TheliaMain\PropelResolver;

class ImageService implements ResetInterface
{
    public const MAX_ALLOWED_SIZE_FACTOR = 2;

    /**
     * Rendered copies stored for one source image. Requests beyond are still answered,
     * from a temporary file, so the public directory cannot grow without bound.
     */
    public const MAX_STORED_VARIANTS_PER_IMAGE = 100;

    /**
     * Largest side an upscaled rendering may reach when twice the source is smaller:
     * a 50 px thumbnail can still be asked at 150 px, never at 99999 px.
     */
    public const MAX_UPSCALED_EDGE = 2000;

    private const TEMPORARY_VARIANT_PREFIX = 'thelia-library-';
    public const LIBRARY = 'library';
    public const PAGE = 'page';

    /**
     * Image rows a listing read ahead of its cards, by source type then image id.
     * See preloadImages().
     *
     * @var array<string, array<int, object>>
     */
    private array $preloadedImages = [];

    /**
     * The same rows grouped by the item they belong to, in position order.
     * See preloadSourceImages().
     *
     * @var array<string, array<int, list<object>>>
     */
    private array $preloadedBySource = [];

    public function __construct(
        private RequestStack $requestStack,
        private readonly CacheManager $cacheManager,
        private readonly ImageVariantService $variantService,
        private readonly ?ImageVariantPolicy $variantPolicy = null,
        #[AutowireIterator(ImageRegionRegistryInterface::TAG)]
        private readonly iterable $regionRegistries = [],
        private readonly ?ImageFormatPolicy $formatPolicy = null,
    ) {
    }

    /**
     * The preloaded rows belong to the request that read them ahead: cleared between
     * requests and console commands so a long-running worker never serves stale images.
     */
    public function reset(): void
    {
        $this->preloadedImages = [];
        $this->preloadedBySource = [];
    }

    /**
     * Reads the given images of one source type in a single query, translations
     * included, so the getImages() calls that follow for each of them cost no query.
     *
     * A listing that renders one visual per card otherwise pays two queries per card —
     * the image row, then its translation — the very N+1 this spares.
     *
     * @param array<int, int|string> $imageIds
     */
    public function preloadImages(string $sourceType, array $imageIds): void
    {
        $missing = [];
        foreach (array_unique(array_filter($imageIds)) as $imageId) {
            if (!isset($this->preloadedImages[$sourceType][(int) $imageId])) {
                $missing[] = (int) $imageId;
            }
        }

        if ([] === $missing) {
            return;
        }

        $query = $this->createQuery($sourceType)->filterById($missing, Criteria::IN);
        $this->joinTranslations($query);

        foreach ($query->find() as $image) {
            $this->preloadedImages[$sourceType][(int) $image->getId()] = $image;
        }
    }

    /**
     * Same as preloadImages(), keyed by the owning item rather than the image: for a menu
     * or a grid of categories that shows the first visual of each, one query for the whole
     * set instead of one per tile. The getImages() calls that ask by `source_id` — with no
     * `img_id`, `position` or `offset` — are then answered from these rows, in position order,
     * with the visibility rule and `limit` applied as the query would.
     *
     * @param array<int, int|string> $sourceIds
     */
    public function preloadSourceImages(string $sourceType, array $sourceIds): void
    {
        $missing = [];
        foreach (array_unique(array_filter($sourceIds)) as $sourceId) {
            if (!isset($this->preloadedBySource[$sourceType][(int) $sourceId])) {
                $missing[] = (int) $sourceId;
            }
        }

        if ([] === $missing) {
            return;
        }

        // Seed every requested id so an item without image is not queried again.
        foreach ($missing as $sourceId) {
            $this->preloadedBySource[$sourceType][$sourceId] = [];
        }

        $query = $this->createQuery($sourceType);
        $filterMethod = \sprintf('filterBy%sId', ucfirst($sourceType));
        $query->$filterMethod($missing, Criteria::IN);
        $this->joinTranslations($query);
        $query->orderByPosition();

        $getSourceId = \sprintf('get%sId', ucfirst($sourceType));
        foreach ($query->find() as $image) {
            $this->preloadedBySource[$sourceType][(int) $image->$getSourceId()][] = $image;
            $this->preloadedImages[$sourceType][(int) $image->getId()] = $image;
        }
    }

    public function getUrlForImage(
        $identifier,
        $format,
        $region = 'full',
        $size = 'max',
        $rotation = 0,
        $quality = 'default',
    ) {
        return "/image-library/$identifier/$region/$size/$rotation/$quality.$format";
    }

    /**
     * The file of one rendering of a library image, written under the public directory on
     * the first request. Every segment is checked before anything touches the disk; see
     * formattedImagePath() for the bound on stored copies.
     */
    public function getUrlForVideo(int $identifier): string
    {
        return "/video-library/$identifier.mp4";
    }

    /**
     * The file of a video of the library, or a 404: an unknown id, a row that
     * is not a video and a file gone from the disk are all missing videos.
     */
    public function videoPath(int $identifier): string
    {
        $video = LibraryImageQuery::create()->findPk($identifier);
        $fileName = $video?->getFileName();

        if (null === $video || !$video->isVideo() || null === $fileName) {
            throw new HttpException(404, 'Video not found');
        }

        $path = TheliaLibrary::getImageDirectory().$fileName;

        if (!is_file($path)) {
            throw new HttpException(404, 'Video not found');
        }

        return $path;
    }

    public function geFormattedImage(
        $identifier,
        $region,
        $size,
        $rotation,
        $quality,
        $format,
    ) {
        $request = ImageVariantRequest::fromUrlSegments((string) $region, (string) $size, (string) $rotation, (string) $quality, (string) $format);

        if (!ctype_digit((string) $identifier)) {
            throw new HttpException(404, 'Image not found');
        }
        $identifier = (int) $identifier;

        return $this->formattedImagePath(
            THELIA_WEB_DIR.'image-library'.DS.$identifier,
            fn (): ImageInterface => $this->openImage($identifier),
            $request,
            fn (): ?array => $this->storedImageDimensions($identifier),
            fn (string $region): bool => $this->regionIsRegistered($identifier, $region),
        );
    }

    private function regionIsRegistered(int $identifier, string $region): bool
    {
        foreach ($this->regionRegistries as $registry) {
            if ($registry->isRegistered($identifier, $region)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Width and height of a stored image, read from the header of its file (no decoding), the
     * figures a rendering is measured on. The row's own figures answer for a file that cannot
     * be read: they can be stale after a file was replaced, which is why they come second.
     *
     * @return array{int, int}|null
     */
    private function storedImageDimensions(int $identifier): ?array
    {
        [$imageModel, $path] = $this->findStoredFile($identifier);

        $dimensions = @getimagesize($path);
        if (false !== $dimensions && $dimensions[0] > 0 && $dimensions[1] > 0) {
            return [$dimensions[0], $dimensions[1]];
        }

        if ($imageModel->getWidth() > 0 && $imageModel->getHeight() > 0) {
            return [(int) $imageModel->getWidth(), (int) $imageModel->getHeight()];
        }

        return null;
    }

    /**
     * Renders the request from the source the closure opens, stores the copy under
     * $variantDirectory and returns its path. A copy already stored is returned as is.
     *
     * Each new spelling of a request is a new file: past MAX_STORED_VARIANTS_PER_IMAGE copies
     * for one source, the rendering goes to a temporary file instead, which the caller deletes
     * once sent (isTemporaryVariant()).
     *
     * A request the ImageVariantPolicy does not allow answers 404 once the stored copy is
     * ruled out, before the source is opened: a copy that is there costs no more than the
     * lookup it always cost.
     *
     * @param \Closure(): ImageInterface         $openSource
     * @param \Closure(): ?array{int, int}|null  $sourceDimensions width and height of the source,
     *                                                             read without decoding it; the
     *                                                             policy asks only for a `W,*` size
     *                                                             or a region
     * @param \Closure(string): bool|null        $regionIsRegistered whether a registry knows the region
     */
    public function formattedImagePath(string $variantDirectory, \Closure $openSource, ImageVariantRequest $request, ?\Closure $sourceDimensions = null, ?\Closure $regionIsRegistered = null): string
    {
        $storedPath = $variantDirectory.DS.$request->relativePath();

        if (is_file($storedPath)) {
            return $storedPath;
        }

        $this->variantPolicy?->assertAllowed($request, $sourceDimensions, $regionIsRegistered);

        try {
            $image = $openSource();
            $image = $this->applyRegion($image, $request->region);
            $image = $this->applySize($image, $request->size);
            $image = $this->applyRotation($image, $request->rotation, $request->format);
            $image = $this->applyQuality($image, $request->quality);
        } catch (ImagineInvalidArgumentException|ImagineOutOfBoundsException) {
            throw new HttpException(400, 'Size out of bound');
        }

        if ($this->storedVariantCount($variantDirectory) >= self::MAX_STORED_VARIANTS_PER_IMAGE) {
            $temporaryPath = tempnam(sys_get_temp_dir(), self::TEMPORARY_VARIANT_PREFIX);
            if (false === $temporaryPath) {
                throw new \RuntimeException('Failed to create a temporary image file');
            }
            $image->save($temporaryPath, $this->saveOptions($request->format));

            return $temporaryPath;
        }

        $directory = \dirname($storedPath);
        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException(\sprintf('Failed to create %s file in cache directory', $directory));
        }

        $image->save($storedPath, $this->saveOptions($request->format));

        return $storedPath;
    }

    /**
     * The encoder settings of a rendering: the shop's quality for its format, and the
     * strongest lossless compression of a PNG.
     *
     * Without them the encoder decides, and Imagick keeps the quality of the source: a
     * library image uploaded at quality 100 was rendered at 100 in every size and format,
     * a 960 px wide WebP weighing 370 kB where quality 80 gives 69 kB. A JPEG takes the
     * quality the shop sets for its product images, a WebP or an AVIF the one it sets for
     * that format.
     *
     * @return array{format: string, quality: int, png_compression_level: int}
     */
    private function saveOptions(string $format): array
    {
        $modernFormat = ImageFormat::tryFrom($format);

        $quality = null === $modernFormat
            ? (int) ConfigQuery::read('default_images_quality_percent', 75)
            : ($this->formatPolicy?->qualityFor($modernFormat) ?? $modernFormat->defaultQuality());

        return [
            'format' => $format,
            'quality' => max(1, min(100, $quality)),
            // Set apart: Imagine would otherwise derive it from the quality, and a PNG is lossless.
            'png_compression_level' => 9,
        ];
    }

    /**
     * Whether formattedImagePath() returned a rendering it did not store, to delete once sent.
     */
    public function isTemporaryVariant(string $path): bool
    {
        return \dirname($path) === rtrim(sys_get_temp_dir(), DS)
            && str_starts_with(basename($path), self::TEMPORARY_VARIANT_PREFIX);
    }

    private function storedVariantCount(string $variantDirectory): int
    {
        if (!is_dir($variantDirectory)) {
            return 0;
        }

        $count = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($variantDirectory, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->isFile() && ++$count >= self::MAX_STORED_VARIANTS_PER_IMAGE) {
                break;
            }
        }

        return $count;
    }

    public function applyRegion(ImageInterface $image, $region)
    {
        if ($region === 'full') {
            return $image;
        }

        $height = $image->getSize()->getHeight();
        $width = $image->getSize()->getWidth();

        if ($region === 'square') {
            $squareSize = min($width, $height);

            return $image->crop(
                new Point(($width - $squareSize) / 2, ($height - $squareSize) / 2),
                new Box($squareSize, $squareSize)
            );
        }

        // If region start with pct: values are percent of size
        $regionMode = !str_contains($region, 'pct:') ? 'value' : 'percentage';
        $values = explode(',', str_replace('pct:', '', $region));

        if (\count($values) !== 4) {
            throw new HttpException(400, 'Bad region value');
        }

        $xPositionValue = $regionMode === 'value' ? $values[0] : $width * $values[0] / 100;
        $yPositionValue = $regionMode === 'value' ? $values[1] : $height * $values[1] / 100;

        $widthValue = $regionMode === 'value' ? $values[2] : $width * $values[2] / 100;
        $heightValue = $regionMode === 'value' ? $values[3] : $height * $values[3] / 100;

        // If width or height + start position go outside of image crop the width and/or height
        if (($xPositionValue + $widthValue) > $width) {
            $widthValue = $width - $xPositionValue;
        }
        if (($yPositionValue + $heightValue) > $height) {
            $heightValue = $height - $yPositionValue;
        }

        if ($height <= 0 || $width <= 0) {
            throw new HttpException(400, 'Size out of bound');
        }

        return $image->crop(
            new Point($xPositionValue, $yPositionValue),
            new Box($widthValue, $heightValue)
        );
    }

    public function applySize(ImageInterface $image, $size)
    {
        $upscaleMode = str_contains($size, '^');
        $keepAspectRatio = str_contains($size, '!');
        $borders = str_contains($size, '*');
        $size = str_replace('^', '', $size);
        $size = str_replace('!', '', $size);
        $size = str_replace('*', '', $size);

        if ($size === 'max') {
            if (!$upscaleMode) {
                return $image;
            }

            return $image->resize($this->getMaxSize($image));
        }

        $width = $image->getSize()->getWidth();
        $height = $image->getSize()->getHeight();

        if (str_contains($size, 'pct:')) {
            $values = explode(':', $size);
            if (!isset($values[1])) {
                throw new HttpException(400, 'Bad size values');
            }

            $percent = $values[1];

            if (!$upscaleMode && $percent > 100) {
                throw new HttpException(400, 'Size out of bound');
            }

            $this->assertWithinUpscaleBound($image, (float) $percent * $width / 100, (float) $percent * $height / 100);

            return $image->resize(
                new Box(
                    $percent * $width / 100,
                    $percent * $height / 100,
                )
            );
        }

        $values = explode(',', $size);

        if (\count($values) !== 2) {
            throw new HttpException(400, 'Bad size values');
        }

        if ('' === $values[0] || '' === $values[1]) {
            [$newWidth, $newHeight] = $keepAspectRatio
                ? [$values[0] ?: $values[1], $values[1] ?: $values[0]]
                : self::completeSize($values[0], $values[1], $width, $height);
        } else {
            [$newWidth, $newHeight] = $values;
        }

        if ($keepAspectRatio) {
            $originalRatio = $width / $height;
            $askedRatio = $newWidth / $newHeight;
            // Keep the ratio and take the larger image possible but not greater than asked width and height
            $newWidth = $askedRatio <= $originalRatio ? $newWidth : $newHeight * $originalRatio;
            $newHeight = $askedRatio >= $originalRatio ? $newHeight : $newWidth / $originalRatio;
        }

        if (!$upscaleMode && ($newWidth > $width || $newHeight > $height)) {
            throw new HttpException(400, 'Size out of bound');
        }

        $this->assertWithinUpscaleBound($image, (float) $newWidth, (float) $newHeight);
        if ($borders) {
            $this->assertWithinUpscaleBound($image, (float) $values[0], (float) $values[1]);
        }

        $resizedImage = $image->resize(
            new Box(
                $newWidth,
                $newHeight,
            )
        );

        if ($borders) {
            $palette = new RGB();
            $canvas = new Box($values[0], $values[1]);
            $canvasInstance = $this->getImagineInstance()
                ->create($canvas, $palette->color('fff', 0));

            $borderWidth = (int) (($values[0] - $resizedImage->getSize()->getWidth()) / 2);
            $borderHeight = (int) (($values[1] - $resizedImage->getSize()->getHeight()) / 2);

            return $canvasInstance
                ->paste($resizedImage, new Point($borderWidth, $borderHeight));
        }

        return $resizedImage;
    }

    /**
     * The missing side of a `w,` or `,h` size, at the proportions of the image it applies to.
     *
     * @return array{int|string, int|string}
     */
    private static function completeSize(string $askedWidth, string $askedHeight, int $width, int $height): array
    {
        if ('' === $askedWidth) {
            return [max(1, (int) round((int) $askedHeight * $width / $height)), $askedHeight];
        }

        return [$askedWidth, max(1, (int) round((int) $askedWidth * $height / $width))];
    }

    /**
     * Twice the source, or MAX_UPSCALED_EDGE for a source smaller than half of it: beyond,
     * a single request would allocate an image of any size.
     */
    private function assertWithinUpscaleBound(ImageInterface $image, float $width, float $height): void
    {
        $size = $image->getSize();

        if ($width > max($size->getWidth() * self::MAX_ALLOWED_SIZE_FACTOR, self::MAX_UPSCALED_EDGE)
            || $height > max($size->getHeight() * self::MAX_ALLOWED_SIZE_FACTOR, self::MAX_UPSCALED_EDGE)) {
            throw new HttpException(400, 'Size out of bound');
        }
    }

    public function applyRotation(ImageInterface $image, $rotation, $format)
    {
        if (str_contains($rotation, '!')) {
            $image = $image->flipHorizontally();
        }

        $rotation = str_replace('!', '', $rotation);

        if (!is_numeric($rotation)) {
            throw new HttpException(400, 'Bad rotation values');
        }

        $rotationValue = (float) $rotation;

        if (0 > $rotationValue || $rotationValue > 360) {
            throw new HttpException(400, 'Rotation out of bound');
        }

        $color = new RGB();
        $alpha = \in_array(
            strtolower($format),
            [
                'png',
                'gif',
                'webp',
                'tiff',
                'jp2',
            ]
        ) ? 0 : 100;

        return $image->rotate($rotationValue, $color->color('fff', $alpha));
    }

    public function applyQuality(ImageInterface $image, $quality)
    {
        if (!\in_array($quality, ['color', 'gray', 'default', 'bitonal'])) {
            throw new HttpException(400, 'Bad quality values');
        }

        if ($quality === 'gray') {
            $image->effects()->grayscale();
        }

        return $image;
    }

    /**
     * The stored file name of an image.
     *
     * Kept as a method although it now reads a plain column: the name used to
     * live in the translation table and be resolved through the session
     * language, so callers rely on this indirection.
     */
    public function getImageFileName(
        ?LibraryImage $image = null,
    ) {
        return $image?->getFileName();
    }

    public function getImageModel($identifier, $type = 'library', $imageId = null)
    {
        $query = LibraryImageQuery::create();

        if (null !== $imageId) {
            $query
            ->filterById($imageId);
        } else {
            $query
                ->useLibraryItemImageQuery()
                ->filterByItemType($type)
                ->filterByItemId($identifier)
                ->endUse();
        }

        return $query->find();
    }

    public function openImage($identifier)
    {
        [$imageModel, $path] = $this->findStoredFile($identifier);

        // Imagine cannot draw an SVG: a cleaned one is only served as it is
        // stored, and one stored before the library cleaned them must not
        // reach ImageMagick either.
        if (str_ends_with(strtolower($path), '.'.LibraryImageFileNamer::SVG_EXTENSION)) {
            throw new HttpException(400, 'Bad format value');
        }

        return $this->getImagineInstance()->open($path);
    }

    /**
     * An SVG the library cleaned when it stored it: recorded as SVG, under a
     * name the library generated. A `.svg` file stored before 2.4.0 was
     * never cleaned, whether a type was recorded for it or not: it is not
     * served as SVG.
     */
    public function isSvg(LibraryImage $image): bool
    {
        return 'image/svg+xml' === $image->getMimeType()
            && 1 === preg_match(LibraryImageFileNamer::STORED_SVG_NAME_PATTERN, (string) $this->getImageFileName($image));
    }

    /**
     * The stored SVG of an image, served as it is: no region, size, rotation
     * or quality applies to a drawing the browser scales itself.
     */
    public function getSvgFilePath(int|string $identifier): string
    {
        [$imageModel, $path] = $this->findStoredFile($identifier);

        if (!$this->isSvg($imageModel)) {
            throw new HttpException(400, 'Bad format value');
        }

        return $path;
    }

    /**
     * The image whose file is on disk, or a 404.
     */
    public function findStoredImage(int|string $identifier): LibraryImage
    {
        [$imageModel] = $this->findStoredFile($identifier);

        return $imageModel;
    }

    /**
     * @return array{LibraryImage, string}
     */
    private function findStoredFile(int|string $identifier): array
    {
        $imageModel = LibraryImageQuery::create()->filterById($identifier)->findOne();

        // A video of the library is not an image: the image stack cannot open
        // it, and the video route serves it.
        if (null === $imageModel || $imageModel->isVideo()) {
            throw new HttpException(404, 'Image not found');
        }
        $fileName = $this->getImageFileName($imageModel);
        $path = TheliaLibrary::getImageDirectory().$fileName;

        // A row whose file was removed from disk is a missing image, not a
        // broken server: Imagine would otherwise raise a RuntimeException and
        // the request would answer 500.
        if (null === $fileName || !is_file($path)) {
            throw new HttpException(404, 'Image not found');
        }

        return [$imageModel, $path];
    }

    public function getImagineInstance()
    {
        $driver = ConfigQuery::read('imagine_graphic_driver', 'gd');

        switch ($driver) {
            case 'imagick':
                $image = new ImagickImagine();
                break;
            case 'gmagick':
                $image = new GmagickImagine();
                break;
            case 'gd':
            default:
                $image = new Imagine();
        }

        return $image;
    }

    public function getMaxSize(ImageInterface $image)
    {
        return new Box($image->getSize()->getWidth() * 2, $image->getSize()->getHeight() * 2);
    }

    public function getImageDataWithType(array $params): array
    {
        $sourceType = $params['source_type'];
        $sourceId = $params['source_id'] ?? null;
        $imageId = $params['img_id'] ?? null;
        $position = $params['position'] ?? null;
        $visible = $params['visible'] ?? 1;

        // One image asked by id, with no positional narrowing: a preloaded row answers it.
        if (null !== $imageId && null === $position && !isset($params['offset'])
            && isset($this->preloadedImages[$sourceType][(int) $imageId])) {
            $image = $this->preloadedImages[$sourceType][(int) $imageId];

            if (1 === $visible && !$image->getVisible()) {
                return [];
            }

            return [$this->imageData($image, $sourceType)];
        }

        // The images of one item, with no positional narrowing: preloaded rows answer it too.
        if (null === $imageId && null !== $sourceId && null === $position && !isset($params['offset'])
            && isset($this->preloadedBySource[$sourceType][(int) $sourceId])) {
            $rows = $this->preloadedBySource[$sourceType][(int) $sourceId];

            if (1 === $visible) {
                $rows = array_values(array_filter($rows, static fn (object $row): bool => (bool) $row->getVisible()));
            }
            if (isset($params['limit'])) {
                $rows = \array_slice($rows, 0, (int) $params['limit']);
            }

            return array_map(fn (object $row): array => $this->imageData($row, $sourceType), $rows);
        }

        /** @var ProductImageQuery $query */
        $query = $this->createSearchQuery($sourceType, $sourceId, $imageId);

        if (null !== $position) {
            $query->filterByPosition($position);
        }
        if (1 === $visible) {
            $query->filterByVisible($visible);
        }
        if (isset($params['limit'])) {
            $query->limit($params['limit']);
        }
        if (isset($params['offset'])) {
            $query->offset($params['offset']);
        }

        // Translations come with the rows instead of one lazy query per image.
        $this->joinTranslations($query);

        $query->orderByPosition();
        $images = [];
        foreach ($query as $image) {
            $images[] = $this->imageData($image, $sourceType);
        }

        return $images;
    }

    /**
     * @param object $image a xxxImage model: every source type shares the same accessors
     */
    private function imageData(object $image, string $sourceType): array
    {
        $image->setLocale($this->currentLocale());

        return [
            'path' => $image->getFile() ? '/'.$sourceType.'/'.$image->getFile() : '',
            'title' => $image->getTitle(),
            // The text a screen reader reads instead of the image. Module images and cores older than 3.4 have none.
            'alt' => method_exists($image, 'getAlt') ? $image->getAlt() : null,
            'description' => $image->getDescription(),
            'chapo' => $image->getChapo(),
            'postscriptum' => $image->getPostscriptum(),
            'id' => $image->getId(),
        ];
    }

    private function joinTranslations(ModelCriteria $query): void
    {
        $locale = $this->currentLocale();

        if (null !== $locale && method_exists($query, 'joinWithI18n')) {
            $query->joinWithI18n($locale);
        }
    }

    private function currentLocale(): ?string
    {
        return $this->requestStack?->getCurrentRequest()?->getSession()?->getLang()->getLocale();
    }

    private function camelToSnake(string $string): string {
        return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $string));
    }

    private function createQuery(string $source): ModelCriteria
    {
        $queryClass = 'Thelia\\Model\\'.ucfirst($source).'ImageQuery';
        if (!class_exists($queryClass)) {
            $tableMapClass = PropelResolver::getTableMapByTableName($this->camelToSnake($source).'_image');
            $tableMap = new $tableMapClass();
            /** @var ModelCriteria $queryClass */
            $queryClass = $tableMap->getClassName().'Query';
        }

        // xxxImageQuery::create()
        $method = new \ReflectionMethod($queryClass, 'create');

        return $method->invoke(null); // Static !
    }

    private function createSearchQuery($source, $sourceId, $imageId = null)
    {
        $search = $this->createQuery($source);
        $queryClass = $search::class;

        $filterMethod = \sprintf('filterBy%sId', $imageId ? '' : $source);

        // $query->filterByXXX(id)
        $method = new \ReflectionMethod($queryClass, $filterMethod);
        $method->invoke($search, $imageId ?? $sourceId);

        return $search;
    }

    public function getProcessedImages(array $imagesData, array|string $filters, ?string $placeholder): array
    {
        $processedImages = [];
        if (!\is_array($filters)) {
            $filters = ['default' => $filters];
        }

        foreach ($imagesData as $data) {
            $sources = [];
            if ($data['path'] && isset($data['image_id']) && true === ($data['is_svg'] ?? false)) {
                // No filter can draw an SVG: every breakpoint gets the file as
                // it is stored, which the browser scales itself.
                foreach (array_keys($filters) as $breakpoint) {
                    $sources[] = [
                        'breakpoint' => $breakpoint,
                        'url' => $this->getUrlForImage($data['image_id'], LibraryImageFileNamer::SVG_EXTENSION),
                        'variants' => [],
                    ];
                }
            } elseif ($data['path']) {
                $offersModernFormats = $this->variantService->offersModernFormats();

                foreach ($filters as $breakpoint => $filter) {
                    // A shop that offers nothing but the source format keeps the rendering it
                    // has, resolve URL for a not-yet-generated image included. As soon as it
                    // offers a modern format the image is written here instead: a <picture>
                    // whose fallback costs a redirect would pay that redirect on every first
                    // view, once per image.
                    $url = $offersModernFormats
                        ? $this->variantService->sourceUrl($data['path'], $filter)
                        : $this->cacheManager->getBrowserPath($data['path'], $filter);

                    $sources[] = [
                        'breakpoint' => $breakpoint,
                        'url' => $url,
                        // Most efficient format first, and empty for a shop that offers none.
                        // The <img> always falls back to the url above.
                        'variants' => $offersModernFormats
                            ? $this->variantService->variantsFor($data['path'], $filter)
                            : [],
                    ];
                }
            }
            $processedImages[] = [
                'sources' => $sources,
                'data' => $data,
            ];
        }

        return !empty($processedImages) ? $processedImages : $this->getFallbackImg($placeholder);
    }

    protected function getLibraryImageData($imageQuery)
    {
        $locale = $this->requestStack?->getCurrentRequest()?->getSession()?->getLang()->getLocale();

        $images = [];

        foreach ($imageQuery as $image) {
            $image->setlocale($locale);
            $images[] = [
                'path' => $this->getImageFileName($image),
                'title' => $image->getTitle(),
                'id' => $image->getTitle(),
                'image_id' => $image->getId(),
                'is_svg' => $this->isSvg($image),
            ];
        }

        return $images;
    }

    public function getImages(array $params): array
    {
        if ($params['source_type'] === self::LIBRARY || $params['source_type'] === self::PAGE) {
            $imageModel = $this->getImageModel($params['source_id'] ?? null, $params['source_type'], $params['img_id'] ?? null);
            $imagesData = $imageModel ? $this->getLibraryImageData($imageModel) : [];
        } else {
            $imagesData = $this->getImageDataWithType($params);
        }

        return $this->getProcessedImages($imagesData, $params['filters'], $params['placeholder'] ?? null);
    }


    private function getFallbackImg(?string $placeholder): array
    {
        return [
            [
               'sources' => [
                   [
                       'breakpoint' => 'default',
                       'url' => $placeholder ?? ''
                   ]
               ],
               'data' => []
            ]
           ];
    }
}
