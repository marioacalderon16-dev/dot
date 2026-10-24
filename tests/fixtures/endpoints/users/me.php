<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Response;
use Dot\Tests\Loaded;

Loaded::$files[] = basename(__FILE__);

return Endpoint::get('/users/me', fn () => ['me' => true]);
