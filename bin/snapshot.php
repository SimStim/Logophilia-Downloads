#!/usr/bin/env php
<?php

declare(strict_types=1);

use Logophilia\Downloads\Cli\SnapshotCommand;

require dirname(__DIR__) . '/bootstrap.php';

date_default_timezone_set('UTC');

exit((new SnapshotCommand(dirname(__DIR__)))->run($argv));
