<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Tests\Unit;

use Exponential\MultiKernel\Add\AddContext;
use Exponential\MultiKernel\CodeIgniter\Add\CodeIgniterAddSteps;
use Exponential\MultiKernel\CodeIgniter\Add\Skeleton;
use Exponential\MultiKernel\CodeIgniter\Companion\AssertionCheck;
use Exponential\MultiKernel\CodeIgniter\Kernel\CodeIgniterKernel;
use Exponential\MultiKernel\CodeIgniter\Kernel\CodeIgniterKernelFactory;
use Exponential\MultiKernel\CodeIgniter\Run\CodeIgniterRunProvider;
use Exponential\MultiKernel\Compatibility\CompatibilityChecker;
use Exponential\MultiKernel\Identity\AssertionSigner;
use Exponential\MultiKernel\Identity\Identity;
use Exponential\MultiKernel\Identity\KeyRing;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\System\ComposerRunnerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;

final class CodeIgniterUnitTest extends TestCase
{
    /**
     * @var string
     */
    private const SECRET = 'codeigniter-companion-secret-32b';

    private string $project;
    /** @var list<list<string>> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mkb-ci-add-' . bin2hex(random_bytes(4));
        (new Filesystem())->dumpFile($this->project . '/composer.json', '{"require": {}}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    public function testCompanionAcceptsTheBundleSignatureOnly(): void
    {
        $sign = static fn (string $aud): string => (new AssertionSigner(new KeyRing(['k1' => self::SECRET])))->sign(new Identity('7', 'reader', ['member']), $aud, 'GET', '/private', '', 'rid');
        self::assertSame('reader', AssertionCheck::verify($sign('shop'), 'GET', '/private', '', ['k1' => self::SECRET], 'shop')['login']);
        $this->expectExceptionMessage('wrong audience');
        AssertionCheck::verify($sign('blog'), 'GET', '/private', '', ['k1' => self::SECRET], 'shop');
    }

    public function testFactory(): void
    {
        $f = new CodeIgniterKernelFactory();
        self::assertTrue($f->supports('codeigniter', KernelMode::InProcess, []));
        self::assertFalse($f->supports('codeigniter', KernelMode::Proxy, []));
        $k = $f->create('shop', ['root' => '/srv/app', 'public_base_url' => 'https://www.example.com/shop']);
        self::assertSame('codeigniter', $k->getKernelType());
        self::assertTrue($k->matches(Request::create('https://www.example.com/shop/news')));
        self::assertFalse($k->matches(Request::create('https://www.example.com/blog')));
        $this->expectExceptionMessage('needs "root"');
        $f->create('shop', []);
    }

    public function testSuperglobalsDropPlatformCookiesAndTheMount(): void
    {
        $r = Request::create('https://www.example.com/shop/news?p=2', 'GET', [], ['PHPSESSID' => 'p', 'eZSESSID9' => 'l', 'IBX_SESSION_ID_x' => 'i', 'ci_shop_session' => 's']);
        $r->headers->set('X-Request-Id', 'rid-1');
        $g = CodeIgniterKernel::superglobalsFor($r, '/shop', true);
        self::assertSame('rid-1', $g['_SERVER']['HTTP_X_REQUEST_ID'], 'headers set on the request reach the application');
        self::assertSame(['ci_shop_session' => 's'], $g['_COOKIE']);
        self::assertSame('/news?p=2', $g['_SERVER']['REQUEST_URI']);
        self::assertArrayNotHasKey('HTTP_COOKIE', $g['_SERVER']);
        self::assertSame(['p' => '2'], $g['_GET']);
    }

    public function testFilterRegistration(): void
    {
        $filters = "<?php\nclass Filters {\n    public array \$aliases = [\n        'csrf' => CSRF::class,\n    ];\n    public array \$globals = [\n        'before' => [\n            // 'csrf',\n        ],\n    ];\n}\n";
        $registered = Skeleton::registerFilter($filters);
        self::assertStringContainsString("'expmkb' => \\App\\Filters\\VerifyExponentialIdentity::class,", $registered);
        self::assertMatchesRegularExpression("/'before' => \\[\\s*'expmkb',/", $registered);
        self::assertSame($registered, Skeleton::registerFilter($registered), 'idempotent');
        self::assertSame($filters, Skeleton::unregisterFilter($registered));
    }

    public function testSparkShimAndRefusals(): void
    {
        $shim = CodeIgniterRunProvider::shim('/p/vendor/autoload.php', '/p/codeigniter/shop');
        self::assertStringContainsString('bootSpark', $shim);
        self::assertStringContainsString("'/p/codeigniter/shop' . '/public'", $shim);
        self::assertNotNull((new CodeIgniterRunProvider())->refuse(['serve']));
        self::assertNull((new CodeIgniterRunProvider())->refuse(['migrate']));
    }

    /** @return array{0: list<\Exponential\MultiKernel\Add\AddStep>, 1: AddContext} */
    private function steps(string $mode): array
    {
        $calls = &$this->calls;
        $composer = new class($calls) implements ComposerRunnerInterface {
            /**
             * @var list<list<string>>
             */
            private array $calls;

            /** @param list<list<string>> $calls */
            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function run(string $projectDir, array $arguments): void
            {
                $this->calls[] = $arguments;
                if ('create-project' === $arguments[0]) {
                    $fs = new Filesystem();
                    $fs->dumpFile($arguments[2] . '/app/Config/Filters.php', "<?php\nclass Filters {\n    public array \$aliases = [\n    ];\n    public array \$globals = [\n        'before' => [\n        ],\n    ];\n}\n");
                    $fs->dumpFile($arguments[2] . '/spark', '');
                }
                if ('require' === $arguments[0]) {
                    $fs = new Filesystem();
                    $fw = $projectDir . '/vendor/codeigniter4/framework';
                    $fs->dumpFile($fw . '/app/Config/Paths.php', "<?php\nclass Paths {\n    public string \$systemDirectory = __DIR__ . '/../../vendor/codeigniter4/framework/system';\n}\n");
                    $fs->mkdir([$fw . '/public', $fw . '/writable']);
                }
            }
        };
        $decision = (new CompatibilityChecker())->decide('6.x', 'codeigniter', '4', $mode);
        $context = new AddContext('shop', 'codeigniter', '4', '6.x', $decision, $this->project, 'www.example.com', 'mysql', ['kernel' => 'codeigniter', 'mode' => $decision->mode, 'public_base_url' => '/shop'], ['pool-user' => 'example']);

        return [(new CodeIgniterAddSteps($composer))->steps($context), $context];
    }

    public function testAddInProcess(): void
    {
        [$steps, $context] = $this->steps('in-process');
        self::assertSame(['composer', 'app', 'encryption-key'], array_map(static fn ($s) => $s->name, $steps));
        foreach ($steps as $step) {
            ($step->apply)();
        }
        self::assertSame([['require', 'codeigniter4/framework:^4.7', '--no-scripts']], $this->calls);
        $paths = (string) file_get_contents($this->project . '/codeigniter/shop/app/Config/Paths.php');
        self::assertStringContainsString("'" . $this->project . "/vendor/codeigniter4/framework/system'", $paths);
        self::assertArrayNotHasKey('app.baseURL', $context->instance['options']['env'], 'CodeIgniter refuses a relative baseURL');
        self::assertStringStartsWith('hex2bin:', (string) file_get_contents($this->project . '/var/multi-kernel/secrets/shop-encryption-key'));
    }

    public function testAddProxy(): void
    {
        [$steps, $context] = $this->steps('proxy');
        self::assertSame(['project', 'proxy', 'encryption-key'], array_map(static fn ($s) => $s->name, $steps));
        foreach ($steps as $step) {
            ($step->apply)();
        }
        $app = $this->project . '/codeigniter/shop';
        self::assertSame([['create-project', 'codeigniter4/appstarter:^4.7', $app, '--no-scripts']], $this->calls);
        self::assertStringContainsString('namespace App\\Filters;', (string) file_get_contents($app . '/app/Filters/VerifyExponentialIdentity.php'));
        self::assertStringContainsString("'expmkb',", (string) file_get_contents($app . '/app/Config/Filters.php'));
        self::assertMatchesRegularExpression('/^encryption.key = hex2bin:[0-9a-f]{64}$/m', (string) file_get_contents($app . '/.env'));
        self::assertSame('fastcgi', $context->instance['transport']['type']);
        self::assertSame('assertion', $context->instance['identity']['mode']);
        ($steps[1]->rollback)();
        self::assertStringNotContainsString('expmkb', (string) file_get_contents($app . '/app/Config/Filters.php'));
    }
}
