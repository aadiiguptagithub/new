<?php

use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Api', 'Database', 'Console', 'Security', 'Snapshot', 'Integration');
