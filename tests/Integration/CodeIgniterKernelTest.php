<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Tests\Integration;

use Exponential\MultiKernel\CodeIgniter\Add\Skeleton;
use Exponential\MultiKernel\CodeIgniter\Companion\VerifyExponentialIdentity;
use Exponential\MultiKernel\CodeIgniter\Kernel\CodeIgniterKernelFactory;
use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\Runtime\GlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

/** CodeIgniter 4's application starter, in-process, against the real framework (a dev dependency). */
final class CodeIgniterKernelTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testRequestsInProcess(): void
    {
        $fs = new Filesystem();
        $root = sys_get_temp_dir() . '/mkb-ci-app-' . bin2hex(random_bytes(4));
        Skeleton::copyStarter($fs, \dirname(__DIR__, 2) . '/vendor/codeigniter4/framework', $root);
        // The companion, as kernel:add registers it, from this package's namespace.
        $filters = Skeleton::registerFilter((string) file_get_contents($root . '/app/Config/Filters.php'));
        $fs->dumpFile($root . '/app/Config/Filters.php', str_replace('\\App\\Filters\\VerifyExponentialIdentity', '\\' . VerifyExponentialIdentity::class, $filters));
        putenv('EXP_MKB_INSTANCE=shop');
        putenv('EXP_MKB_KEYS=' . json_encode(['k1' => base64_encode(str_repeat('c', 32))]));
        try {
            $before = GlobalState::capture();
            $kernel = (new CodeIgniterKernelFactory())->create('shop', [
                'root' => $root,
                'public_base_url' => 'https://www.example.com/shop',
                'options' => ['strip_prefix' => true, 'env' => ['CI_ENVIRONMENT' => 'production', 'app.baseURL' => 'https://www.example.com/shop/']],
            ]);

            $response = $kernel->handle(Request::create('https://www.example.com/shop/', 'GET', [], ['PHPSESSID' => 'platform']));
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('CodeIgniter', (string) $response->getContent());
            self::assertSame([], $before->diff(GlobalState::capture()), 'platform state unchanged');
            self::assertArrayNotHasKey('CI_ENVIRONMENT', $_SERVER, 'the application\'s environment stays inside the guard');
            self::assertNull(VerifyExponentialIdentity::claims());

            self::assertSame(404, $kernel->handle(Request::create('https://www.example.com/shop/missing-page'))->getStatusCode());

            $signed = Request::create('https://www.example.com/shop/');
            $signed->headers->set(VerifyExponentialIdentity::HEADER, (new AssertionSigner(new KeyRing(['k1' => str_repeat('c', 32)])))->sign(new Identity('7', 'reader', ['member']), 'shop', 'GET', '/', '', 'rid'));
            self::assertSame(200, $kernel->handle($signed)->getStatusCode(), 'the third request, after two resets');
            self::assertSame(['login' => 'reader', 'roles' => ['member']], VerifyExponentialIdentity::claims());

            $other = (new CodeIgniterKernelFactory())->create('blog', ['root' => $root . '-other', 'public_base_url' => '/blog']);
            $this->expectExceptionMessage('has to use proxy mode');
            $other->handle(Request::create('https://www.example.com/blog/'));
        } finally {
            putenv('EXP_MKB_INSTANCE');
            putenv('EXP_MKB_KEYS');
            $fs->remove($root);
        }
    }
}
