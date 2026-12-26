<?php

declare(strict_types=1);

// Infection runs on its own autoloader from tools/infection, which does not know the project's mutators.
require_once __DIR__ . '/GuardRemoval.php';
