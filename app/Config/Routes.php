<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

$routes->group('api', ['namespace' => 'App\Controllers\Api'], static function (RouteCollection $routes): void {
    $routes->get('status', 'Status::index');

    $routes->post('upload', 'Upload::create');
    $routes->delete('jobs/(:segment)/files/(:segment)', 'Upload::delete/$1/$2');

    $routes->get('targets', 'Targets::index');

    $routes->get('session/jobs', 'Jobs::mine');
    $routes->get('session/draft', 'Jobs::draft');
    $routes->post('jobs', 'Jobs::create');
    $routes->get('jobs/(:segment)/download', 'Jobs::download/$1');
    $routes->get('jobs/(:segment)', 'Jobs::show/$1');
    $routes->delete('jobs/(:segment)', 'Jobs::cancel/$1');

    // Sisanya di bawah /api selalu JSON (bukan halaman HTML 404 CI4).
    $routes->match(['get', 'post', 'put', 'patch', 'delete', 'options'], '(:any)', 'Status::notFound');
});
