#!/usr/bin/env php
<?php

declare(strict_types=1);

use Logophilia\Downloads\Cli\BasicAuthSetupCommand;

require dirname(__DIR__) . '/bootstrap.php';

date_default_timezone_set('UTC');

exit((new BasicAuthSetupCommand(dirname(__DIR__)))->run($argv));
