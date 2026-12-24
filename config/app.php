<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'name' => 'HRMS API',
    'timezone' => Env::get('APP_TIMEZONE', 'Asia/Phnom_Penh'),
];
