# Objectiveweb Router Instructions

## Application Entry Point

Use `public/index.php` as the web entry point. Load Composer and initialize the router and its dependency rules in an application bootstrap before calling `$app->controller($path, Controller::class)`. Each call checks the current request immediately. A matching controller that sends a response ends the request. Register specific paths before broader base paths, and put the 404 response after the registrations.

```php
<?php
// src/bootstrap.php

use Objectiveweb\Router;

require dirname(__DIR__) . '/vendor/autoload.php';

return new Router();
```

```php
<?php
// public/index.php

use App\Controller\HomeController;
use App\Controller\ItemsController;
use Objectiveweb\Router;

$app = require dirname(__DIR__) . '/src/bootstrap.php';

$app->controller('/items', ItemsController::class);
$app->controller('/', HomeController::class);

Router::respond('Not found', 404);
```

Register shared dependencies with `$app->addRule(Service::class, ['shared' => true])` before dispatch. Dice resolves type-hinted constructor dependencies. The controller's optional `before($method, $action, $params)` and verb-specific hooks such as `beforePost($action, $params)` run before the action. A hook can return the argument array to use for dispatch.

## Controller Dispatch

For a controller registered at `/items`, the router uses these method candidates in order:

| Request | Method candidates |
| --- | --- |
| `GET /items` or `GET /items/` | `index()` |
| `POST /items` | `post()` |
| `GET /items/search` | `getSearch()`, `search()`, `get()` |
| `POST /items/search` | `postSearch()`, `search()`, `post()` |
| `PUT /items/details` | `putDetails()`, `details()`, `put()` |
| `PATCH /items/details` | `patchDetails()`, `details()`, `patch()` |
| `DELETE /items/details` | `deleteDetails()`, `details()`, `delete()` |

- The first callable candidate wins. If none is callable, the router reports a 404, subject to its CORS preflight handling.
- When a named action matches, its first URL segment is consumed. Remaining segments are passed to the action in order. For example, `GET /items/search/recent` calls `getSearch('recent', $_GET)` when that method exists. When the verb fallback is used, the first segment stays in the arguments. For example, `GET /items/42` calls `get('42', $_GET)` when no named action matches.
- A hyphen in an action segment becomes an underscore in the method candidate. For example, `GET /items/by-name` first tries `getBy_name()`.
- For `POST`, `PUT`, and `PATCH`, the last action argument comes from the request body. An `array` parameter selects the built-in parser. If empty bodies are valid, account for the parser returning an empty string. For other verbs, the router appends `$_GET`.

## Controllers and Services

- A conventional layout puts controllers in `src/Controller/` and services in `src/Service/`. Follow the host application's autoloading and namespace conventions.
- Controllers handle HTTP input, request-specific checks, calls to services, and response preparation. Use controller hooks for shared request checks. Return associative arrays for template data and preserve submitted values when redisplaying a failed form.
- Services own business validation, persistence, and reusable operations. Inject dependencies through constructors and use transactions for related writes that must succeed together. See the [DB package instructions](../db/AGENTS.md).
- For example, `ItemsController::post()` can read a submitted form and call `ItemService::create($data)`. The service validates the item and saves it. The controller can then redirect with `Router::redirect('/items', 303)`, which ends the request.

## Templates

- Templates live under the application's `templates/` directory. The router first looks for a file named after the action, then one named after the lowercase HTTP verb.
- Name a template after the dispatched method. For a document-root entry point and a controller registered at `/items`, use `templates/items/index.php` for `index()` and `templates/items/getSearch.php` for `getSearch()`.
- The controller response passes through to the router when no template is found or the request takes the JSON response path.
