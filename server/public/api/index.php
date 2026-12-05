<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use Mikokonect\Api;
use Mikokonect\Request;

Api::dispatch(Request::method(), Request::path());
