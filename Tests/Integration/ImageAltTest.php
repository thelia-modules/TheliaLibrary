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

use Thelia\Model\Product;
use Thelia\Model\ProductImage;
use Thelia\Test\IntegrationTestCase;
use TheliaLibrary\Service\ImageService;

/**
 * The data of an image carries its alternative text, so a template can print the alt the merchant wrote for it
 * instead of the title.
 */
final class ImageAltTest extends IntegrationTestCase
{
    public function testTheDataOfAProductImageCarryItsAlternativeText(): void
    {
        if (!method_exists(ProductImage::class, 'getAlt')) {
            self::markTestSkipped('This core has no alternative text on the images.');
        }

        $product = new Product();
        $product->setRef('TL-ALT-'.bin2hex(random_bytes(4)))->setVisible(1)->save();

        $image = new ProductImage();
        $image->setProductId($product->getId())->setFile('front.jpg')->setVisible(1)->setPosition(1)
            ->setLocale('en_US')->setTitle('Front')->setAlt('The jacket seen from the front')
            ->save();

        /** @var ImageService $service */
        $service = $this->getService(ImageService::class);
        $data = $service->getImageDataWithType(['source_type' => 'product', 'source_id' => $product->getId()]);

        self::assertCount(1, $data);
        self::assertSame('Front', $data[0]['title']);
        self::assertSame('The jacket seen from the front', $data[0]['alt']);
    }
}
