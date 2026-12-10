<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

View::redirect(Auth::user() ? 'dashboard.php' : 'login.php');
