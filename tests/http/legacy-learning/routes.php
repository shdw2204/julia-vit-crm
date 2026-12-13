<?php
// Loaded only in the isolated CI application for the historical assignment tests.
$routes->group('teacher', ['filter'=>'teacher'], static function($routes) {
    $routes->get('fixtures', 'LearningFixtures::library');
    $routes->post('fixtures/create', 'LearningFixtures::create');
    $routes->get('fixtures/program/(:num)', 'LearningFixtures::program/$1');
    $routes->get('fixtures/program/(:num)/assign', 'LearningFixtures::assignmentForm/$1');
    $routes->post('fixtures/program/(:num)/(metadata|draft|publish|archive|copy|node|assign)', 'LearningFixtures::changeProgram/$1/$2');
    $routes->post('fixtures/plan/(:num)/upgrade', 'Learning::changePlan/$1/upgrade');
});
