<?php

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Binds the feature tests to the application's TestCase, so they can boot
| Laravel and reach the database.
|
*/

pest()->extend(Tests\TestCase::class)->in('Feature');
