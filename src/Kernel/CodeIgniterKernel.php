<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\CodeIgniter\Kernel;

use CodeIgniter\Boot;
use CodeIgniter\CodeIgniter;
use CodeIgniter\Config\Factories;
use CodeIgniter\Config\Services;
use CodeIgniter\Database\Config as DatabaseConfig;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\HTTPExceptionInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Exponential\MultiKernel\Kernel\ForeignKernelInterface;
use Exponential\MultiKernel\Kernel\KernelMode;
use Exponential\MultiKernel\Proxy\RoutePath;
use Exponential\MultiKernel\Runtime\StateGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CodeIgniter 4 running inside the platform's PHP process, through CodeIgniter's own worker mode
 * (`Boot::bootWorker()`, CodeIgniter 4.7 and later): booted once, then reset after every request
 * the way CodeIgniter's FrankenPHP worker does (services, factories, events, database).
 *
 * - CodeIgniter defines its paths as constants (APPPATH, FCPATH ...), so a process holds one
 *   CodeIgniter application; a second one with another root is refused (proxy mode instead).
 * - Every call runs inside the bundle's StateGuard: superglobals, cwd, handlers and buffers are
 *   put back; the application's environment exists only inside the guard.
 * - Platform session and login cookies never reach the application.
 */
final class CodeIgniterKernel implements ForeignKernelInterface
{
    /**
     * @readonly
     */
    private string $name;
    /**
     * @readonly
     */
    private string $root;
    /**
     * @var array<string, string>
     *
     * @readonly
     */
    private array $env = [];
    /**
     * @readonly
     */
    private ?string $mount = null;
    /**
     * @readonly
     */
    private bool $stripPrefix = false;
    /**
     * @var mixed[]
     */
    public const PLATFORM_COOKIES = ['PHPSESSID', 'eZSESSID*', 'IBX_SESSION_ID*', 'REMEMBERME', 'is_logged_in'];

    private static ?string $processRoot = null;
    private static ?CodeIgniter $app = null;

    /**
     * @readonly
     */
    private StateGuard $guard;

    /** @var array<string, mixed> request superglobals for the next run */
    private array $requestGlobals = [];

    /** @param array<string, string> $env */
    public function __construct(
        string $name,
        string $root,
        array $env = [],
        ?string $mount = null,
        bool $stripPrefix = false
    ) {
        $this->name = $name;
        $this->root = $root;
        $this->env = $env;
        $this->mount = $mount;
        $this->stripPrefix = $stripPrefix;
        $this->guard = new StateGuard($root . '/public', function (): void {
            foreach ($this->env as $key => $value) {
                $_SERVER[$key] = $_ENV[$key] = $value;
            }
            foreach (['_SERVER', '_GET', '_POST', '_COOKIE', '_FILES', '_REQUEST'] as $key) {
                if (isset($this->requestGlobals[$key]) && \is_array($this->requestGlobals[$key])) {
                    $GLOBALS[$key] = '_SERVER' === $key ? $this->requestGlobals[$key] + $this->env : $this->requestGlobals[$key];
                }
            }
        });
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getKernelType(): string
    {
        return 'codeigniter';
    }

    public function getMode(): string
    {
        return KernelMode::InProcess;
    }

    /**
     * @return mixed
     */
    public function runInside(callable $callback)
    {
        if (null !== self::$processRoot && self::$processRoot !== $this->root) {
            throw new \LogicException(sprintf('This process already runs the CodeIgniter application in %s; CodeIgniter keeps its paths in constants, so "%s" (%s) has to use proxy mode.', self::$processRoot, $this->name, $this->root));
        }

        return $this->guard->run(function () use ($callback) {
            $this->boot();

            return $callback();
        });
    }

    public function matches(Request $request): bool
    {
        return null !== $this->mount && RoutePath::under($this->mount, $request->getPathInfo());
    }

    public function reset(): void
    {
        // CodeIgniter resets after every request (see handle()); nothing is kept between requests
        // except what its worker mode keeps (the booted framework and configuration).
    }

    public function handle(Request $request): Response
    {
        $this->requestGlobals = self::superglobalsFor($request, $this->mount, $this->stripPrefix);

        $result = $this->runInside(static function (): array {
            $app = self::$app;
            if (null === $app) {
                throw new \LogicException('CodeIgniter did not boot.');
            }
            DatabaseConfig::reconnectForWorkerMode();
            Services::reconnectCacheForWorkerMode();
            $app->resetForWorkerMode();
            Services::superglobals()
                ->setServerArray($_SERVER)
                ->setGetArray($_GET)
                ->setPostArray($_POST)
                ->setCookieArray($_COOKIE)
                ->setFilesArray($_FILES)
                ->setRequestArray($_REQUEST);
            $app->setContext('web');
            $level = ob_get_level();
            ob_start();
            $leaked = '';
            try {
                $response = $app->run(null, true);
            } catch (HTTPExceptionInterface $e) {
                // CodeIgniter leaves 404 and other HTTP errors to its exception handler, which sends
                // headers itself; in-process the application's error view is rendered here instead.
                $response = self::errorResponse($e);
            } finally {
                // CodeIgniter ends the buffers it opened itself; whatever is left above ours is output.
                while (ob_get_level() > $level) {
                    $leaked = (string) ob_get_clean() . $leaked;
                }
                self::cleanUp();
            }
            if (!$response instanceof ResponseInterface) {
                throw new \LogicException('CodeIgniter returned no response.');
            }

            return [$response, $leaked];
        });

        return self::toSymfony($result[0], $result[1] . $this->guard->lastLeakedOutput());
    }

    private function boot(): void
    {
        if (null !== self::$app) {
            return;
        }
        if (!is_file($this->root . '/app/Config/Paths.php')) {
            throw new \RuntimeException(sprintf('%s/app/Config/Paths.php is missing.', $this->root));
        }
        if (!\defined('FCPATH')) {
            \define('FCPATH', $this->root . '/public' . \DIRECTORY_SEPARATOR);
        }
        require_once $this->root . '/app/Config/Paths.php';
        $paths = new \Config\Paths();
        require_once $paths->systemDirectory . '/Boot.php';
        if (!method_exists(Boot::class, 'bootWorker')) {
            throw new \RuntimeException(sprintf('CodeIgniter in %s predates worker mode (4.7); run "%s" in proxy mode.', $this->root, $this->name));
        }
        self::$app = Boot::bootWorker($paths);
        self::$processRoot = $this->root;
    }

    private static function cleanUp(): void
    {
        $config = config('WorkerMode');
        if (Services::has('session')) {
            Services::session()->close();
        }
        DatabaseConfig::cleanupForWorkerMode();
        Factories::reset();
        if ($config instanceof \Config\WorkerMode) {
            Services::resetForWorkerMode($config);
            Events::cleanupForWorkerMode($config->resetEventListeners);
        }
    }

    private static function errorResponse(HTTPExceptionInterface $e): ResponseInterface
    {
        $status = $e instanceof \Throwable && $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
        $view = APPPATH . 'Views/errors/html/' . (\in_array($status, [400, 404], true) ? 'error_' . $status : 'production') . '.php';
        $body = '';
        if (is_file($view)) {
            $message = $e instanceof \Throwable && 'production' !== ENVIRONMENT ? $e->getMessage() : '';
            $level = ob_get_level();
            ob_start();
            try {
                (static function (string $view, string $message): void {
                    include $view;
                })($view, $message);
            } finally {
                while (ob_get_level() > $level) {
                    $body = (string) ob_get_clean() . $body;
                }
            }
        }

        return Services::response()->setStatusCode($status)->setBody($body);
    }

    private static function toSymfony(ResponseInterface $ci, string $leaked): Response
    {
        $response = new Response($leaked . (string) $ci->getBody(), $ci->getStatusCode());
        foreach ($ci->headers() as $name => $header) {
            $values = \is_array($header) ? array_map(static fn ($h): string => $h->getValueLine(), $header) : [$header->getValueLine()];
            $response->headers->set((string) $name, $values);
        }
        foreach ($ci->getCookieStore()->display() as $cookie) {
            $response->headers->set('set-cookie', $cookie->toHeaderString(), false);
        }

        return $response;
    }

    /** @return array<string, array<mixed>> */
    public static function superglobalsFor(Request $request, ?string $mount, bool $strip): array
    {
        $cookies = $request->cookies->all();
        foreach (array_keys($cookies) as $cookie) {
            foreach (self::PLATFORM_COOKIES as $pattern) {
                if (0 === substr_compare($pattern, '*', -strlen('*')) ? 0 === strncmp((string) $cookie, substr($pattern, 0, -1), strlen(substr($pattern, 0, -1))) : $cookie === $pattern) {
                    unset($cookies[$cookie]);
                }
            }
        }
        $server = $request->server->all();
        foreach ($request->headers->all() as $name => $values) {
            $key = strtoupper(str_replace('-', '_', (string) $name));
            $server[\in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] = implode(', ', array_map('strval', (array) $values));
        }
        unset($server['HTTP_COOKIE']);
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        if ($strip && null !== $mount && 0 === strncmp($uri, rtrim($mount, '/'), strlen(rtrim($mount, '/')))) {
            $uri = substr($uri, \strlen(rtrim($mount, '/'))) ?: '/';
            if ('/' !== $uri[0]) {
                $uri = '/' . $uri;
            }
        }
        $server['REQUEST_URI'] = $uri;
        $server['SCRIPT_NAME'] = '/index.php';
        $server['PHP_SELF'] = '/index.php';
        $server['REQUEST_METHOD'] = $request->getMethod();
        $get = $request->query->all();
        $post = $request->request->all();

        return ['_SERVER' => $server, '_GET' => $get, '_POST' => $post, '_COOKIE' => $cookies, '_FILES' => $request->files->all() ? $_FILES : [], '_REQUEST' => $get + $post];
    }
}
