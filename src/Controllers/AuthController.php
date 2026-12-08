<?php
declare(strict_types=1);

class AuthController
{
    public static function showLogin(): void
    {
        view('login');
    }

    public static function login(): void
    {
        if (Auth::attempt($_POST['username'] ?? '', $_POST['password'] ?? '')) {
            header('Location: /');
            exit;
        }
        view('login', ['error' => 'Invalid username or password']);
    }

    public static function showRegister(): void
    {
        view('register');
    }

    public static function register(): void
    {
        $result = Auth::register($_POST['username'] ?? '', $_POST['password'] ?? '', $_POST['email'] ?? '');
        if ($result['ok']) {
            header('Location: /login?registered=1');
            exit;
        }
        view('register', ['error' => $result['error']]);
    }

    public static function logout(): void
    {
        Auth::logout();
        header('Location: /login');
        exit;
    }
}