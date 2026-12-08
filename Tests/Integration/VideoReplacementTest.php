<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace TheliaLibrary\Tests\Integration;

use Symfony\Component\HttpFoundation\File\File;
use Thelia\Test\IntegrationTestCase;
use TheliaLibrary\Model\LibraryImageQuery;
use TheliaLibrary\Service\LibraryImageService;
use TheliaLibrary\TheliaLibrary;

/**
 * An image replaced by a video no longer has the width and height of the image:
 * the library cannot read those of a video, as when it stores one from the start.
 */
final class VideoReplacementTest extends IntegrationTestCase
{
    // A 1x1 PNG, written out so the test does not need GD to make one.
    private const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89\0\0\0\rIDATx\xdac\xfc\xcf\xc0P\x0f\0\x04\x85\x01\x80\x84\xa9\x8c!\0\0\0\0IEND\xaeB`\x82";

    /** @var list<string> */
    private array $writtenFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->writtenFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        $this->writtenFiles = [];

        parent::tearDown();
    }

    public function testReplacingAnImageByAVideoClearsItsWidthAndHeight(): void
    {
        /** @var LibraryImageService $service */
        $service = $this->getService(LibraryImageService::class);

        $image = $service->createImage(new File($this->temporaryFile(self::PNG)), 'Picture', 'en_US');
        $this->writtenFiles[] = TheliaLibrary::getImageDirectory().$image->getFileName();
        self::assertSame(1, $image->getWidth());
        self::assertSame(1, $image->getHeight());

        $service->updateImage($image->getId(), new File($this->temporaryFile(self::mp4Bytes())), null, 'en_US');

        $stored = LibraryImageQuery::create()->findPk($image->getId());
        $this->writtenFiles[] = TheliaLibrary::getImageDirectory().$stored->getFileName();

        self::assertSame('video/mp4', $stored->getMimeType());
        self::assertNull($stored->getWidth());
        self::assertNull($stored->getHeight());
    }

    private function temporaryFile(string $content): string
    {
        $path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.uniqid('library-video-', true);
        file_put_contents($path, $content);
        $this->writtenFiles[] = $path;

        return $path;
    }

    /**
     * The smallest file libmagic names video/mp4: an ftyp box, then a moov box
     * holding an empty mvhd.
     */
    private static function mp4Bytes(): string
    {
        $box = static fn (string $type, string $payload = ''): string => pack('N', 8 + \strlen($payload)).$type.$payload;
        $movieHeader = str_repeat("\0", 12).pack('NN', 1000, 0).pack('Nn', 0x10000, 0x100).str_repeat("\0", 10)
            .pack('N9', 0x10000, 0, 0, 0, 0x10000, 0, 0, 0, 0x40000000).str_repeat("\0", 24).pack('N', 2);

        return $box('ftyp', 'isom'.pack('N', 512).'isomiso2avc1mp41').$box('moov', $box('mvhd', $movieHeader)).$box('free');
    }
}
