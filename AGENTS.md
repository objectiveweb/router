# Objectiveweb Router — application development instructions

These instructions describe the router v3 implementation in this repository (PHP 8.1+, Composer, Objectiveweb Dice). They are intended for developers and coding agents working on applications that consume the library. Inspect the application's installed version and local conventions before changing existing code; do not apply legacy v2 APIs to v3.

## Application structure and bootstrap

Prefer a single front controller in `public/index.php`, with Composer dependencies, configuration, templates and application source outside the public document root. A typical layout is `src/Controller/`, `src/Service/`, `src/Repository/`, `templates/`, `public/` and `test/`; follow the application's PSR-4 configuration rather than requiring these exact directories.

```php
<?php
// src/bootstrap.php
use Objectiveweb\Router;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = new Router(dirname(__DIR__), [
    'debug' => false,
    'template.layout' => 'main', // Omit if the application has no layout.
]);
$app->addRule(App\Service\ItemService::class, ['shared' => true]);

return $app;
```

```php
<?php
// public/index.php
use App\Controller\ItemsController;
use Objectiveweb\Router;

$app = require dirname(__DIR__) . '/src/bootstrap.php';

$app->GET('/', static fn (): string => 'Home');
$app->controller('/items', ItemsController::class);

Router::respond('Not found', 404);
```

Configure the web server to serve static assets and send other requests to the front controller. Router uses `REQUEST_METHOD`, `SCRIPT_NAME`, `REQUEST_URI`, `REDIRECT_URL` and `PATH_INFO`; it derives the latter two when missing. Ensure the server/rewrite configuration provides consistent paths, especially under subdirectories or when running PHP's built-in server. Do not expose the source tree, vendor directory, secrets or templates through the web server.

## Routing and dependency injection

- Router is an immediate regex dispatcher, not a route registry. `route()`, verb helpers and `controller()` match the current request as soon as called. Configure DI, serializers and middleware before the first dispatch.
- Register specific routes first and broad regexes/root controllers last. A non-null callback result is sent immediately (normally HTTP 200) and terminates execution. A null result falls through. A matching controller with no callable action raises 404 instead of trying later registrations.
- `controller('/', HomeController::class)` matches every path; it is not an exact home-page route. Use `GET('/')` for an exact root route. A final `Router::respond(..., 404)` handles unmatched routes; it bypasses request after-hooks. For a negotiated exception envelope, an explicit final catch-all route may instead throw a 404.
- Paths are regex fragments. Escape literal regex metacharacters, prefer non-capturing groups `(?:...)` for grouping only, and use positional capture groups. Do not interpolate untrusted input into route expressions.
- `GET()` (also HEAD), `DELETE()` append `$_GET`; `POST()`, `PUT()`, `PATCH()` append the decoded body. `route('GET /items/([0-9]+)', $callback, $extra)` passes captures followed by explicit arguments, without appending request data. Raw `route()` has no implicit HEAD support; use `(?:GET|HEAD)` explicitly.
- `controller($pattern, Controller::class, ...$args)` uses Dice; explicit constructor arguments precede regex captures from the controller prefix. The rest of the path is used for action resolution. An existing controller object is also accepted; it is not constructed by Dice. Class callbacks `[Controller::class, 'method']` are constructed through Dice using regex captures; those captures are also passed to the method.
- Use `$app->addRule($class, $rule)` for shared dependencies, constructor parameters and interface substitutions; `$app->create($class, $args)` resolves instances. Prefer constructor injection over globals or creating services inside controllers. Shared instances belong to this container, not a distributed or cross-request singleton.
- `$app->run('App\\Controller')` attempts to resolve the first segment to a capitalized `*Controller` class, falling back to `HomeController` when no class exists. Prefer explicit registrations when endpoint exposure and authorization must be easy to audit.
- There is no route table, reverse named routing, automatic global 405/Allow response or generic OPTIONS support. Implement explicit routes or application middleware when needed. Treat each Router instance as request-scoped; do not reuse it across requests in a persistent worker.

## Controller dispatch

For a controller bound to `/items`, the router resolves the following candidates in order (arguments shown are supplied by the router):

| Request | Method candidates |
| --- | --- |
| `GET /items` or `GET /items/` | `index($query)` |
| `HEAD /items` | `index($query)`; no response body |
| `POST /items` | `post($body)` |
| `PUT /items` | `put($body)` |
| `PATCH /items` | `patch($body)` |
| `DELETE /items` | `delete($query)` |
| `GET /items/42` | `get('42', $query)` when no named action matches |
| `GET /items/search/recent` | `getSearch('recent', $query)`, `search('recent', $query)`, `get('search', 'recent', $query)` |
| `POST /items/search` | `postSearch($body)`, `search($body)`, `post('search', $body)` |
| `OPTIONS /items/search` | `optionsSearch($query)`, `search($query)`, `options('search', $query)` unless CORS preflight terminates first |

- The first callable candidate wins. Named actions consume the first segment; verb fallbacks keep it. Remaining segments are passed as strings in order, including empty trailing segments after a named action or ID. Normalize or reject unexpected segments deliberately; the literal first segment `0` is treated as empty by the current implementation.
- Hyphens in action names become underscores (`by-name` becomes `getBy_name()` for GET). HEAD resolves exactly as GET; legacy `head()` and `headFoo()` are not selected. Middleware still sees the actual method (uppercase in request middleware, lowercase in controller middleware).
- Prefer verb-prefixed actions for readability, but **do not treat method names as an HTTP verb allowlist**. The unprefixed fallback can select any callable public method by its name, including methods named with a different verb prefix. Public helpers and inherited methods can also become actions. Keep internal helpers private/protected, avoid magic dispatch, and explicitly enforce allowed methods before state changes. For a strict API surface, use verb-specific regex routes to explicitly selected callbacks and apply request middleware or explicit guards (controller attributes do not run for raw routes).
- Validate path parameter counts, identifiers and method permissions; the dispatcher does not validate the application's action signature or domain semantics. Reserve named actions so they do not collide with identifiers.

## Request data and validation

Query data is appended for methods other than POST, PUT and PATCH. Those three append a body; query parameters remain available separately in `$_GET`. Request data is untrusted, even if parsed or type-hinted. The body parser returns `mixed`:

| Content-Type | Default parser result |
| --- | --- |
| `application/json` or a `+json` media type | Decoded JSON value (array, scalar or null); malformed/empty JSON throws 400 |
| `application/x-www-form-urlencoded` | PHP form array or parsed raw form array |
| `multipart/form-data` | PHP `$_POST` array; files are separate in `$_FILES` |
| Missing or unsupported type | Non-empty PHP form array if available, otherwise raw body string (possibly empty) |

`Router::parse_post_body(false)` returns raw input; `parse_post_body(true, false)` decodes JSON objects as objects. The router does not implement multipart parsing for non-POST methods; confirm the PHP runtime's behavior before accepting such requests.

For controller body methods, the final declared parameter controls parsing:

- A named `array` type selects the default parser, not automatic shape validation. A scalar JSON value or raw string may therefore cause a TypeError and a 500. For untrusted JSON APIs, accept `mixed` (or validate before invoking the typed handler) and explicitly reject invalid shapes with 400/422 and unsupported media types with 415.
- A named class type uses automatic JMS Serializer deserialization when JMS is installed; JSON syntax is checked first and unsupported/missing JSON media types yield 415. JMS is an optional application dependency (`composer require jms/serializer`), not a production dependency of Router. Without it, the ordinary parser/custom hook is used. Deserialization is not business validation, and mapping failures need not be 4xx automatically.
- Otherwise a public `_deserialize($rawBody)` hook, if present, receives the raw body; absent that hook, the default parser is used. This is not the old controller `before()` mechanism. Beware that a public `_deserialize` method is also potentially reachable through convention-based routing.

Validate the expected input shape, fields, lengths, types, ownership and authorization; whitelist writable fields instead of passing request arrays directly to repositories. Set body/upload limits in the web server and PHP. Protect cookie/session-authenticated mutations against CSRF; CORS is not CSRF protection. Keep upload handling explicit, validating file size/type and storing files outside the document root.

## Middleware and request lifecycle

Use `Objectiveweb\Router\Middleware` repeatable attributes for controller middleware. Legacy controller `before()`, `beforePost()` and similar hooks are **not invoked automatically** in v3.

```php
use Objectiveweb\Router\Middleware;
use Objectiveweb\Router\MiddlewareInterface;

class RequireAuthentication implements MiddlewareInterface
{
    public function __construct(private AuthService $auth) {}

    public function before(string $method, string $fn, array $params): array
    {
        if (!$this->auth->check()) {
            throw new \RuntimeException('Authentication required', 401);
        }

        return $params;
    }

    public function after(
        string $method, string $fn, array $params, mixed $response
    ): mixed {
        return $response;
    }
}

#[Middleware(RequireAuthentication::class)]
class ItemsController
{
    public function __construct(private ItemService $items) {}

    public function index(array $query): array
    {
        return ['items' => $this->items->list($query)];
    }
}
```

Middleware arguments after the class name are constructor arguments resolved by Dice. Router defaults (`'middlewares' => [ClassName::class => [...]]`) are followed by class and method attributes. A narrower scope **replaces** definitions of the same middleware class at broader scopes; repeated attributes at the winning scope remain in order. Do not unintentionally override an authentication/authorization policy with a weaker method attribute. `before()` must return the entire positional argument array; `after()` returns the response (possibly transformed). Hooks may be implemented separately without the interface.

Global request middleware (`RequestMiddlewareInterface`) is different. Configure `'request.middlewares' => [ClassName::class => [...]]` or a list of class names, or call `$app->addRequestMiddleware(ClassName::class, [...])`. Its `before(string $method, string $path): void` runs once at the first dispatch attempt, before matching; `after(string $method, string $path, mixed $response): mixed` can transform a normal matched response. This also applies to direct regex routes.

Normal controller flow:

1. Request middleware before-hooks, in registration order.
2. Match route; construct controller, resolve method, and parse request arguments.
3. Controller middleware before-hooks, in final declaration order.
4. Controller action.
5. Controller middleware after-hooks, in reverse order.
6. Template selection/content negotiation for returned arrays.
7. Request middleware after-hooks, in reverse order, for a non-null response.
8. Response serialization and emission.

Use request middleware for cross-cutting concerns that need to precede body parsing or controller construction (request IDs, global guards, CORS). Use controller middleware for action-specific authentication/authorization, argument transformation and auditing. Direct routes do not invoke controller middleware attributes, even when the callback is a controller method.

Throw an exception with the desired HTTP error code to reject requests. Exceptions and terminating `respond()`, `redirect()` or `exit()` calls skip remaining after-hooks; null fallthrough and a direct final 404 may also bypass them. After-hooks are **not** guaranteed cleanup/finally hooks and run before final rendering/serialization. Use explicit transaction boundaries, `try/finally`, server access logs or appropriate shutdown instrumentation for guaranteed cleanup/observability; never rely on after-hooks to commit or roll back a transaction.

### CORS

`$app->setCors('https://app.example')` registers/replaces built-in CORS request middleware. `setCors('*')` disables credentials automatically. For explicit methods and request/response headers:

```php
$app->addRequestMiddleware(\Objectiveweb\Router\CorsMiddleware::class, [
    'https://app.example',
    true, // credentials
    ['GET', 'HEAD', 'POST', 'OPTIONS'],
    ['Authorization', 'Content-Type'],
    ['content-range'],
]);
```

Without an explicit allowed-header list, the middleware reflects requested headers. It emits a fixed configured origin and terminates OPTIONS requests containing Origin and Access-Control-Request-Method with 204 before controller resolution. Order CORS appropriately relative to authentication and tracing. CORS headers do not enforce server-side authentication or allowed HTTP methods.

## Controllers, services and persistence

- Controllers should handle HTTP input, permission checks, calls to application services and response preparation. Keep business rules in services and data access in repositories. Validate object-level permissions and tenant boundaries in services as well as HTTP guards.
- Use transactions around related writes, keep secrets/configuration in the bootstrap/environment, and inject dependencies. Router does not provide session management, authentication, database transactions, validation or CSRF protection. If using `objectiveweb/db`, consult that package's own documentation/AGENTS.md and the application's migration conventions.
- For HTML form errors, preserve only appropriate submitted values, never passwords/tokens. Use a fixed redirect after successful writes (Post/Redirect/Get). `$app->redirect('/items', 303)` is an **instance method**, uses Router URL generation and terminates the request. The default redirect status is 301; choose temporary codes explicitly for normal application navigation.

## Responses, serializers and errors

Return values rather than echoing content so Router can negotiate and emit a response. Normal non-null returns use status 200. `Router::respond($value, $status)` sets an explicit status and terminates; for example `Router::respond(['id' => $id], 201)` or `Router::respond(null, 204)`. Do not return null expecting JSON null or 204; null means continue routing unless passed explicitly to `respond()`. Direct responses bypass remaining middleware and template selection.

- Arrays and other structured values are JSON unless a controller array has a matching HTML template. Strings can be HTML or JSON strings; renderable objects may supply HTML. Avoid returning untrusted strings as HTML, and do not pre-encode a JSON string expecting it to be sent unchanged.
- `Accept` controls negotiation (quality values, wildcards and exclusions); missing Accept behaves like `*/*`. HTML wins ties for strings, ordinary renderable objects and controller arrays with templates. JSON-only values return 406 when JSON is unacceptable. A request's `Content-Type` describes its input, not its preferred output.
- HEAD executes GET handlers, then suppresses the response body. Keep GET/HEAD free of state-changing actions. Informational statuses, 204, 205 and 304 also emit no body.
- Register custom JSON serializers with `Router::addSerializer(Foo::class, $callback)` before dispatch. Lookup is by exact runtime class (or the object at index zero of an array); serializers receive the complete value and may return encoded JSON or a value for `json_encode`. With JMS installed, otherwise-unhandled objects may be serialized through JMS. Prefer explicit response DTOs/arrays and ensure no sensitive attributes are exposed. The serializer registry is static, so avoid request-specific registrations.
- Throw exceptions with codes 400–599 for HTTP errors; other codes become 500. Route callback, DI, action and middleware failures are caught as `Throwable`. The default HTML/JSON error response exposes class/message for 4xx, and redacts 5xx in production while logging the original error. Custom exception serializers bypass that default redaction: sanitize their output explicitly. Unsupported Accept can replace an error status with 406.
- Set `'debug' => true` only in development. Bootstrap failures and errors outside dispatch are not covered by its error boundary. Avoid including secrets in exception messages/logs, and do not use `isAjax()` as an authorization or content negotiation mechanism.
- For 401 challenges, 405/Allow, rate limit headers, downloads, redirects or custom representations, handle the required headers and terminal response explicitly; Router is not a PSR-7 response framework.

## Templates and views

The default template root is `<Composer project root>/templates`; set `template.root` explicitly if using a different layout. An array returned by a controller triggers automatic lookup of the selected method first, then the lowercase resolved verb (HEAD uses `get`). For `/items` mounted on a root `index.php`:

- `index()` → `templates/items/index.php`, then `templates/items/get.php`.
- `getSearch()` → `templates/items/getSearch.php`, then `templates/items/get.php`.
- `post()` → `templates/items/post.php`.

The directory under the template root comes from the front controller's script directory, its basename without `.php` (omitted for `index.php`), and the prefix passed to `controller()`. The first filename comes from the resolved PHP method name. For example, `GET /dns/zones` on `/index.php` with a `/dns` mount resolves to `getZones()` if callable and checks `templates/dns/getZones.php`, then `templates/dns/get.php`. With the same mount on `/v1/index.php`, the public URL is `/v1/dns/zones` and the candidates are `templates/v1/dns/getZones.php` and `templates/v1/dns/get.php`. If `/dns` instead resolves to `getDns()` on a controller mounted at `/` on `/index.php`, lookup starts at `templates/getDns.php`.

Regex controller prefixes are used as written in template paths; prefer explicit `$app->template('items/detail', $data)` for regex mounts or custom view paths. `template()` accepts a name or ordered list of names and returns a `Template` or null if none is readable. A direct Template return offers HTML only; a controller array with an existing template can negotiate HTML or JSON. Do not assume template lookup is applied to verb-helper callbacks.

Use `template.layout => 'main'` to render `templates/_layouts/main.php`, or pass an explicit layout as the third template argument. Array keys become local PHP variables, with renderer locals protected. Layouts receive the already-rendered HTML in `$_contents`. Template data is not automatically escaped; escape untrusted values according to output context.

```php
<h1><?= htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></h1>
<a href="<?= htmlspecialchars($this->url('/items'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">Items</a>
```

A template created by Router can call `$this->url()`; a standalone Template without an owning Router cannot. Use only application-controlled template/layout names: the library checks readability, not containment within the template root. Never derive include paths directly from request input. Keep templates presentation-focused; no database writes or response termination. For layout content, output the already-rendered `$_contents` as HTML rather than escaping it a second time.

## URLs, redirects and production configuration

`$app->url('/items')` generates a script-relative application path, not a named route. `$app->url()`, `$app->url('self')` and `$app->url('')` produce an absolute current URL from server metadata; do not assume they preserve the query string. Use `http_build_query()` and encode individual path segments for dynamic links.

Configure `'trusted.hosts'` with exact public hostnames (no ports; `'*'` opts in to any syntactically valid direct Host). Without this setting, direct HTTP_HOST is ignored in favor of SERVER_NAME/SERVER_PORT. This configuration influences URL generation, not request admission. Configure the web server to reject unknown hosts.

Set `'trusted.proxies'` to only the actual proxy IPs/CIDRs. A trusted proxy may supply one X-Forwarded-Proto, X-Forwarded-Host and X-Forwarded-Port value; comma-separated chains are ignored. Forwarded hosts are syntactically validated but **not** checked against `trusted.hosts`. Ensure the edge proxy removes client-supplied forwarding headers, validates hostnames and writes authoritative values. Do not blindly trust private network ranges.

`$app->redirect($to, $code)` permits absolute HTTP(S) URLs and builds other targets using `url()`. It is not a safe redirect-target validator. Prefer fixed application destinations; if accepting a user-provided return path, validate it against an allowlist or strictly enforce a same-origin path (reject scheme-relative paths, backslashes and control characters). Do not pass raw request data to redirects or headers.

## Application testing and release checklist

Use `composer test` in this library (PHPUnit; CI tests PHP 8.1–8.5 and lowest compatible dependencies). In an application, add service unit tests plus integration tests through the real HTTP front controller: the production router terminates PHP execution when it emits a response, so an HTTP test server/subprocess is preferable for status, headers and body assertions. The library's `test/TestableRouter.php` demonstrates overriding `respond()` for dispatch-only tests; this is not the production lifecycle.

Before releasing an application change, verify:

- Exact and overlapping routes, root and subdirectory deployments, identifiers and unexpected trailing/extra segments, missing actions, wrong methods and HEAD behavior.
- Middleware ordering and overrides, authorization for every reachable action (including unprefixed fallback), tenant isolation, CSRF and direct-route guards.
- Valid JSON, malformed/empty JSON, scalars, null, forms, unsupported media types, uploads and business validation failures.
- HTML/JSON Accept negotiation, template escaping/layouts, explicit status codes, redirects, no-content responses and error redaction; verify custom serializers cannot expose private data.
- Reverse-proxy host/scheme/port behavior, malicious redirect/host inputs, request IDs/logging for errors and terminal responses, and CORS preflight behavior.

Reference implementation: [Router](src/Router.php), [Template](src/Router/Template.php), [middleware](src/Router/), [tests](test/), and [examples](example/). See also [README](README.md), [controller mapping](doc/controller.md) and [middleware documentation](docs/middleware.md). When reading this guide from an installed dependency, prefer the matching version of those files.
