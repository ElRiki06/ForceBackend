<?php

declare(strict_types=1);

// Identity is exclusively Supabase Auth; no Eloquent user provider, passwords or sessions.
return ['defaults' => ['guard' => null, 'passwords' => null], 'guards' => [], 'providers' => [], 'passwords' => []];
