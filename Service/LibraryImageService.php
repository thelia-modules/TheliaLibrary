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

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Translation\Translator;
use TheliaLibrary\Model\LibraryImage;
use TheliaLibrary\Model\LibraryImageQuery;
use TheliaLibrary\Service\Svg\SanitizedSvg;
use TheliaLibrary\Service\Svg\SvgSanitizerInterface;
use TheliaLibrary\TheliaLibrary;

class LibraryImageService
{
    public const LIBRARY_IMAGE_DIR = THELIA_WEB_DIR.'library'.DS.'images'.DS;
    public const LIBRARY_IMAGE_BASE_ROUTE = '/library/images/';

    protected EventDispatcherInterface $eventDispatcher;

    protected RequestStack $requestStack;

    protected ImageService $imageService;

    protected LibraryImageFileNamer $fileNamer;

    protected SvgSanitizerInterface $svgSanitizer;

    public function __construct(
        EventDispatcherInterface $eventDispatcher,
        RequestStack $requestStack,
        ImageService $imageService,
        LibraryImageFileNamer $fileNamer,
        SvgSanitizerInterface $svgSanitizer
    ) {
        $this->eventDispatcher = $eventDispatcher;
        $this->requestStack = $requestStack;
        $this->imageService = $imageService;
        $this->fileNamer = $fileNamer;
        $this->svgSanitizer = $svgSanitizer;
    }

    /**
     * @throws \Exception
     */
    public function createImage(
        File $file,
        ?string $title = null,
        ?string $locale = null
    ): LibraryImage {
        return $this->createOrUpdateImage($file, $title, $locale);
    }

    /**
     * @throws \Exception
     */
    public function updateImage(
        $imageId,
        ?File $file = null,
        ?string $title = null,
        ?string $locale = null
    ): LibraryImage {
        return $this->createOrUpdateImage($file, $title, $locale, $imageId);
    }

    public function deleteImage(
        $imageId
    ): bool {
        $image = LibraryImageQuery::create()
            ->filterById($imageId)
            ->findOne();

        if (null === $image) {
            return false;
        }

        if (null !== $image->getFileName()) {
            (new Filesystem())->remove(TheliaLibrary::getImageDirectory().$image->getFileName());
        }

        $this->discardRenderedVariants((int) $image->getId());

        $image->delete();

        return true;
    }

    public function getImagePublicUrl(
        ?LibraryImage $image = null,
        $width = null,
        $height = null,
        $format = null
    ) {
        if (null == $image) {
            return null;
        }

        if ($image->isVideo()) {
            return $this->imageService->getUrlForVideo((int) $image->getId());
        }

        $fileName = $this->imageService->getImageFileName($image);

        // An image row whose file is missing has no URL to offer, and asking
        // pathinfo() for the extension of nothing is a deprecation.
        if (null === $fileName) {
            return null;
        }

        // A drawing is only served as it is stored: no other format exists.
        $format = $this->imageService->isSvg($image)
            ? LibraryImageFileNamer::SVG_EXTENSION
            : ($format ?? pathinfo($fileName, \PATHINFO_EXTENSION));
        $size = 'max';
        if ($width || $height) {
            $size = $width.','.$height;
        }

        return $this->imageService->getUrlForImage($image->getId(), $format, 'full', $size);
    }

    protected function createOrUpdateImage(
        ?File $file = null,
        ?string $title = null,
        ?string $locale = null,
        ?int $imageId = null
    ) {
        $image = null !== $imageId
            ? LibraryImageQuery::create()->filterById($imageId)->findOne()
            : (new LibraryImage());

        if (null === $image) {
            throw new \Exception(Translator::getInstance()->trans("Can't update an image that doesn't exist"));
        }

        if (null == $locale) {
            $locale = $this->requestStack->getCurrentRequest()->getSession()->getAdminEditionLang()->getLocale();
        }

        $image->setLocale($locale);

        if (null !== $file) {
            $submittedName = method_exists($file, 'getClientOriginalName') ? $file->getClientOriginalName() : $file->getFilename();

            // Read what the file is before anything is written or removed: a
            // submission that is not stored must leave the existing image and
            // the destination directory exactly as they were.
            $imageName = $this->fileNamer->generateFileName($file);
            $svg = str_ends_with($imageName, '.'.LibraryImageFileNamer::SVG_EXTENSION)
                ? $this->writeCleanedSvg($file)
                : null;

            // Remove the file being replaced
            if (null !== $image->getFileName()) {
                $fileSystem = new Filesystem();
                $fileSystem->remove(TheliaLibrary::getImageDirectory().$image->getFileName());
            }

            $movedFile = $file->move(TheliaLibrary::getImageDirectory(), $imageName);

            if (null === $title && null === $image->getTitle()) {
                $title = $submittedName;
            }

            $image->setFileName($imageName);
            $this->describeFile($image, $movedFile, $svg);

            // Resized and converted copies are addressed by image id, not by
            // file name: left in place they keep serving the replaced picture
            // on every page that already points at them.
            if (null !== $imageId) {
                $this->discardRenderedVariants((int) $imageId);
            }
        }

        if (null != $title) {
            $image->setTitle($title);
        }

        $image->save();

        return $image;
    }

    /**
     * Drops the copies rendered on demand under `web/image-library/{id}`.
     *
     * They are rebuilt on the next request, from whatever the file is now.
     */
    protected function discardRenderedVariants(int $imageId): void
    {
        $directory = THELIA_WEB_DIR.'image-library'.DS.$imageId;

        if (is_dir($directory)) {
            (new Filesystem())->remove($directory);
        }
    }

    /**
     * Stores the cleaned document in place of the submitted one. A document
     * the cleaning left as it was keeps its bytes: the sanitizer would only
     * rewrite its layout.
     */
    protected function writeCleanedSvg(File $file): SanitizedSvg
    {
        $submitted = (string) file_get_contents($file->getPathname());
        $svg = $this->svgSanitizer->sanitize($submitted);

        if ($svg->content !== $submitted) {
            (new Filesystem())->dumpFile($file->getPathname(), $svg->content);
        }

        return $svg;
    }

    /**
     * Records what the stored file is, so listings can show its weight, size
     * and format without opening every file on disk.
     */
    protected function describeFile(LibraryImage $image, File $file, ?SanitizedSvg $svg = null): void
    {
        clearstatcache(true, $file->getPathname());

        if (null !== $svg) {
            // The content detection may call an SVG plain text, and the image
            // functions cannot read its size: the sanitizer has both.
            $image
                ->setMimeType('image/svg+xml')
                ->setFileSize($file->getSize() ?: null)
                ->setWidth(max(1, (int) round($svg->width)))
                ->setHeight(max(1, (int) round($svg->height)));

            return;
        }

        $image
            ->setMimeType($file->getMimeType())
            ->setFileSize($file->getSize() ?: null);

        $dimensions = @getimagesize($file->getPathname());

        if (false === $dimensions) {
            // A file whose size cannot be read, a video for one, has none: the
            // dimensions of the file it replaces do not describe it.
            $image
                ->setWidth(null)
                ->setHeight(null);

            return;
        }

        $image
            ->setWidth($dimensions[0])
            ->setHeight($dimensions[1]);
    }
}
