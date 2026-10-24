<?php

declare(strict_types=1);

use Dot\Endpoint;
use Dot\Fail;
use Dot\Http\Response;
use Dot\Tests\Loaded;

Loaded::$files[] = basename(__FILE__);

return Endpoint::post('/users', /** @param array<mixed> $input */ fn (array $input) => Response::created($input));
