<?php

declare(strict_types=1);

use BetterCal\Infra\Db;

// Until 1.5.10: moved all-day events stored as local midnights to UTC
// dates (0.9.16). Every install an update may reach (1.0 or later) has run it,
// and a new database has no rows for it to correct, so since 1.5.10 it does
// nothing; the migration's name stays so the runner counts it as applied.
return static fn(Db $db): string => 'nothing to do';
