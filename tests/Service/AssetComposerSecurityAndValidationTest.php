<?php

declare(strict_types=1);

namespace JBSNewMedia\AssetComposerBundle\Tests\Service;

use JBSNewMedia\AssetComposerBundle\Service\AssetComposer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class AssetComposerSecurityAndValidationTest extends TestCase
{
    private string $projectDir;
    private Filesystem $fs;
    private UrlGeneratorInterface $router;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/asset-composer-sec-'.uniqid();
        $this->fs = new Filesystem();
        $this->fs->mkdir($this->projectDir.'/vendor/test/package');

        $this->router = $this->createStub(UrlGeneratorInterface::class);
        $this->router->method('generate')->willReturn('/ac/test/package/file.css');
    }

    private function createService(string $env = 'dev'): AssetComposer
    {
        return new AssetComposer(
            $this->projectDir,
            $this->router,
            $env,
            'secret',
            ['/vendor/']
        );
    }

    #[Test]
    public function getAssetFileThrowsOnSymlinkTraversal(): void
    {
        $outsideDir = $this->projectDir.'/outside';
        $this->fs->mkdir($outsideDir);
        file_put_contents($outsideDir.'/outside.css', 'body{}');

        $symlinkPath = $this->projectDir.'/vendor/test/package/evil.css';
        @symlink($outsideDir.'/outside.css', $symlinkPath);
        $this->assertTrue(is_link($symlinkPath) || file_exists($symlinkPath), 'Symlink konnte nicht erstellt werden');

        $service = $this->createService('dev');

        $mtime = filemtime($symlinkPath);
        $v = md5('test/package/evil.css#secret#'.$mtime);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Vendor directory traversal detected');

        $service->getAssetFile('test', 'package', 'evil.css', $v);
    }

    #[Test]
    public function getAssetFileNameThrowsOnSymlinkTraversal(): void
    {
        $outsideDir = sys_get_temp_dir().'/outside-'.uniqid();
        $this->fs->mkdir($outsideDir);
        file_put_contents($outsideDir.'/outside.css', 'body{}');

        $vendorDir = $this->projectDir.'/vendor/test/package';
        $this->fs->mkdir($vendorDir);
        $symlinkPath = $vendorDir.'/evil.css';
        @symlink($outsideDir.'/outside.css', $symlinkPath);
        $this->assertTrue(is_link($symlinkPath) || file_exists($symlinkPath));

        $service = $this->createService('dev');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Security violation: attempted directory traversal');

        $service->getAssetFileName('test/package/evil.css');
    }

    #[Test]
    public function getAssetFileNameThrowsOnSymlinkTraversalForAppAssets(): void
    {
        $outsideDir = sys_get_temp_dir().'/outside-'.uniqid();
        $this->fs->mkdir($outsideDir);
        file_put_contents($outsideDir.'/outside.css', 'body{}');

        $assetsDir = $this->projectDir.'/assets';
        $this->fs->mkdir($assetsDir);
        $symlinkPath = $assetsDir.'/evil.css';
        @symlink($outsideDir.'/outside.css', $symlinkPath);
        $this->assertTrue(is_link($symlinkPath) || file_exists($symlinkPath));

        $service = $this->createService('dev');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Security violation: attempted directory traversal');

        $service->getAssetFileName('app/assets/evil.css');
    }

    #[Test]
    public function symlinkedPackageDirectoryIsSupported(): void
    {
        $outsideDir = sys_get_temp_dir().'/asset-composer-pkg-'.uniqid();
        $this->fs->mkdir($outsideDir);
        file_put_contents($outsideDir.'/file.css', 'body{}');

        $this->fs->remove($this->projectDir.'/vendor/test/package');
        $this->assertTrue(@symlink($outsideDir, $this->projectDir.'/vendor/test/package'), 'Symlink konnte nicht erstellt werden');

        try {
            $service = $this->createService('dev');

            $result = $service->getAssetFileName('test/package/file.css');
            $this->assertStringContainsString('?v=', $result);

            $v = md5('test/package/file.css#secret#'.filemtime($outsideDir.'/file.css'));
            $response = $service->getAssetFile('test', 'package', 'file.css', $v);
            $this->assertSame('body{}', $response->getContent());
        } finally {
            $this->fs->remove($outsideDir);
        }
    }

    #[Test]
    public function getAssetFileRejectsSymlinkIntoSiblingWithSamePrefix(): void
    {
        $siblingDir = $this->projectDir.'/vendor/test/package-evil';
        $this->fs->mkdir($siblingDir);
        file_put_contents($siblingDir.'/file.css', 'body{}');
        $this->assertTrue(@symlink($siblingDir.'/file.css', $this->projectDir.'/vendor/test/package/file.css'));

        $v = md5('test/package/file.css#secret#'.filemtime($siblingDir.'/file.css'));

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Vendor directory traversal detected');

        $this->createService('dev')->getAssetFile('test', 'package', 'file.css', $v);
    }

    #[Test]
    public function isFileInsideDirectoryRejectsUnresolvablePaths(): void
    {
        $service = $this->createService('dev');
        $method = new \ReflectionMethod($service, 'isFileInsideDirectory');

        file_put_contents($this->projectDir.'/vendor/test/package/file.css', 'body{}');

        $this->assertFalse($method->invoke($service, $this->projectDir.'/vendor/test/package/missing.css', $this->projectDir.'/vendor/test/package/'));
        $this->assertFalse($method->invoke($service, $this->projectDir.'/vendor/test/package/file.css', $this->projectDir.'/missing/'));
        $this->assertTrue($method->invoke($service, $this->projectDir.'/vendor/test/package/file.css', $this->projectDir.'/vendor/test/package/'));
    }

    #[Test]
    public function getAssetFileThrowsWhenAssetsComposerMissingFilesInDev(): void
    {
        $vendorDir = $this->projectDir.'/vendor/test/package';
        file_put_contents($vendorDir.'/file.css', 'body{}');

        file_put_contents($vendorDir.'/assetscomposer.json', json_encode(['name' => 'pkg']));

        $service = $this->createService('dev');
        $mtime = filemtime($vendorDir.'/file.css');
        $v = md5('test/package/file.css#secret#'.$mtime);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Invalid asset composer file: missing files array');

        $service->getAssetFile('test', 'package', 'file.css', $v);
    }

    #[Test]
    public function getAssetFileThrowsWhenNotAllowedInDevWithFilesDevPresent(): void
    {
        $vendorDir = $this->projectDir.'/vendor/test/package';
        file_put_contents($vendorDir.'/file.css', 'body{}');

        $data = [
            'files' => ['allowed.css'],
            'files-dev' => ['dev-allowed.css'],
        ];
        file_put_contents($vendorDir.'/assetscomposer.json', json_encode($data));

        $service = $this->createService('dev');
        $mtime = filemtime($vendorDir.'/file.css');
        $v = md5('test/package/file.css#secret#'.$mtime);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Asset not allowed in development environment');

        $service->getAssetFile('test', 'package', 'file.css', $v);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->projectDir)) {
            $this->fs->remove($this->projectDir);
        }
    }
}
