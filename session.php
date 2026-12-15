<?php
// C:\xampp3\htdocs\CSHA\core\Session.php

class Session {
    public static function init() {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    public static function set($key, $value) {
        $_SESSION[$key] = $value;
    }

    public static function get($key, $default = null) {
        return $_SESSION[$key] ?? $default;
    }

    public static function has($key) {
        return isset($_SESSION[$key]);
    }

    public static function delete($key) {
        unset($_SESSION[$key]);
    }

    public static function destroy() {
        $_SESSION = [];
        session_destroy();
    }

    public static function setFlash($key, $message) {
        $_SESSION['flash_' . $key] = $message;
    }

    public static function getFlash($key) {
        if (isset($_SESSION['flash_' . $key])) {
            $message = $_SESSION['flash_' . $key];
            unset($_SESSION['flash_' . $key]);
            return $message;
        }
        return null;
    }
}