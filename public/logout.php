<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';

// Logout is POST-only (CSRF-checked in bootstrap) so a link/image cannot log users out.
if (Request::isPost()) {
    AuthService::logout();
    session_start();
    Session::regenerate();
    Session::flash('success', 'You have been logged out securely.');
}
View::redirect('login.php');
