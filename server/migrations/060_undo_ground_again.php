<?php

declare(strict_types=1);

use BetterCal\Infra\Db;

// Until 1.5.10 this ran 058's journal half again for installs updated from a
// development build. That half is gone (058's comment says why); 058's live
// half needs no second run, so this does nothing.
return static fn(Db $db): string => 'nothing to do';
