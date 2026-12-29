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

namespace TheliaLibrary\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Model\ProfileModule;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;
use TheliaLibrary\Model\LibraryImage;
use TheliaLibrary\Model\LibraryImageTag;
use TheliaLibrary\Model\LibraryItemImage;
use TheliaLibrary\Model\LibraryTag;
use TheliaLibrary\TheliaLibrary;

/**
 * The library is managed only by an administrator holding the matching access on the module.
 */
final class LibraryAccessTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
    }

    protected function tearDown(): void
    {
        $this->injector->clear();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function writeProvider(): iterable
    {
        yield 'image creation' => ['POST', '/open_api/library/image', AccessManager::CREATE];
        yield 'image update' => ['POST', '/open_api/library/image/{image}', AccessManager::UPDATE];
        yield 'image deletion' => ['DELETE', '/open_api/library/image/{image}', AccessManager::DELETE];
        yield 'tag list' => ['GET', '/open_api/library/tag', AccessManager::VIEW];
        yield 'tag creation' => ['POST', '/open_api/library/tag', AccessManager::CREATE];
        yield 'tag update' => ['POST', '/open_api/library/tag/{tag}', AccessManager::UPDATE];
        yield 'tag deletion' => ['DELETE', '/open_api/library/tag/{tag}', AccessManager::DELETE];
        yield 'image tagging' => ['POST', '/open_api/library/image_tag', AccessManager::CREATE];
        yield 'image untagging' => ['DELETE', '/open_api/library/image_tag/{imageTag}', AccessManager::DELETE];
        yield 'image link creation' => ['POST', '/open_api/library/item_image', AccessManager::CREATE];
        yield 'image link update' => ['PATCH', '/open_api/library/item_image/{itemImage}', AccessManager::UPDATE];
        yield 'image link deletion' => ['DELETE', '/open_api/library/item_image/{itemImage}', AccessManager::DELETE];
    }

    #[Test]
    #[DataProvider('writeProvider')]
    public function theActionNeedsTheMatchingAccess(string $method, string $uri, string $access): void
    {
        $image = new LibraryImage();
        $image->setLocale('en_US')->setTitle('Image')->save();
        $tag = new LibraryTag();
        $tag->setLocale('en_US')->setTitle('Tag')->save();
        $imageTag = (new LibraryImageTag())->setImageId($image->getId())->setTagId($tag->getId());
        $imageTag->save();
        $itemImage = (new LibraryItemImage())->setImageId($image->getId())->setItemType('product')->setItemId(987654)->setVisible(1);
        $itemImage->save();

        $uri = strtr($uri, ['{image}' => $image->getId(), '{tag}' => $tag->getId(), '{imageTag}' => $imageTag->getId(), '{itemImage}' => $itemImage->getId()]);
        $body = ['imageId' => $image->getId(), 'tagId' => $tag->getId(), 'itemType' => 'product', 'itemId' => 987655, 'title' => 'Changed', 'visible' => true, 'positionMovement' => 'up'];
        $all = [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE];
        $before = $this->snapshot();

        $this->logIn(array_values(array_diff($all, [$access])));
        $this->send($method, $uri, $body);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame($before, $this->snapshot());

        $this->logIn([$access]);
        $this->send($method, $uri, $body);
        // The creation of an image is sent without its file: past the access check, it is a bad request.
        self::assertContains($this->client->getResponse()->getStatusCode(), str_ends_with($uri, '/image') ? [400] : [200, 204]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $method, string $uri, array $body): void
    {
        $this->client->request($method, $uri, [], [], ['CONTENT_TYPE' => 'application/json'], 'GET' === $method ? null : json_encode($body, \JSON_THROW_ON_ERROR));
    }

    private function snapshot(): string
    {
        $connection = $this->getPropelConnection();
        $rows = [];

        foreach (['library_image', 'library_image_i18n', 'library_tag', 'library_tag_i18n', 'library_image_tag', 'library_item_image'] as $table) {
            $rows[] = $connection->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
        }

        return json_encode($rows, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $accesses held on the module
     */
    private function logIn(array $accesses): void
    {
        $admin = $this->createFixtureFactory()->restrictedAdmin([]);
        $access = new AccessManager(0);
        $access->build($accesses);

        (new ProfileModule())
            ->setProfileId($admin->getProfileId())
            ->setModuleId(TheliaLibrary::getModuleId())
            ->setAccess($access->getAccessValue())
            ->save();

        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        // Building the profile leaves a request without a session on the stack, which the pages would read.
        $requestStack = $this->getService(RequestStack::class);
        while (null !== ($request = $requestStack->getCurrentRequest()) && !$request->hasSession()) {
            $requestStack->pop();
        }
    }
}
