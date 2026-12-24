<?php
/*
 * An address that does not exist is answered at once: the framework would first rebuild every route
 * (3 to 10 seconds of the live server for each missing picture). Real addresses are not caught by it.
 *   php tests/Security/nowhere_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Support\Facades\Route;

run(function () {
    $router = app('router');
    ['compiled' => $compiled, 'attributes' => $attributes] = $router->getRoutes()->compile();
    // As on the live server, where the routes are cached.
    $cached = (new CompiledRouteCollection($compiled, $attributes))->setRouter($router)->setContainer(app());
    $match = function (string $method, string $uri) use ($cached) {
        $at = microtime(true);
        $route = $cached->match(Request::create($uri, $method));
        return [$route->getName(), $route->uri(), microtime(true) - $at];
    };
    foreach ([['GET', '/api/nothing-here'], ['GET', '/storage/app/public/customer/profile/none.png'], ['POST', '/wp-login.php'], ['GET', '/.env'], ['PUT', '/admin/nothing/at/all'], ['GET', '/api/customer/ride/nothing/here/at/all']] as [$m, $u]) {
        [$name, , $took] = $match($m, $u);
        check("$m $u: nowhere, at once", $name === 'nowhere' && $took < 0.5, [$name, $took]);
    }
    foreach ([['GET', '/'], ['GET', '/admin/auth/login'], ['GET', '/api/customer/configuration'], ['GET', '/bus'], ['PUT', '/api/customer/ride/update-status/x'], ['GET', '/admin/booking-deposit/cases']] as [$m, $u]) {
        [$name, $uri] = $match($m, $u);
        check("$m $u is still itself", $name !== 'nowhere', $uri);
    }
    [$code, $b] = api('GET', '/api/nothing-here');
    check('the apps get a 404 they can read', $code === 404 && is_array($b), [$code, $b]);
});
