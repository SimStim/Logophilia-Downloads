<?php

declare(strict_types=1);

namespace Logophilia\Downloads;

final class Config
{
    /**
     * Directory containing the API's *.sent counter files on the production
     * server. Override with --source=DIR or DOWNLOADS_SOURCE_DIR.
     */
    public const DEFAULT_SOURCE_DIR = '/home/logophilia/domains/api.logophilia.eu/api/downloads';

    private function __construct()
    {
    }
}
