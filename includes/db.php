<?php
/**
 * Conexión a base de datos (PDO) y acceso a la configuración.
 */

function config(?string $clave = null)
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/../config/config.php';
        if (!empty($cfg['app']['zona_horaria'])) {
            date_default_timezone_set($cfg['app']['zona_horaria']);
        }
    }
    if ($clave === null) {
        return $cfg;
    }
    return $cfg[$clave] ?? null;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $d   = config('db');
        $dsn = "mysql:host={$d['host']};dbname={$d['name']};charset={$d['charset']}";
        try {
            $pdo = new PDO($dsn, $d['user'], $d['pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            http_response_code(500);
            exit('Error de conexión con la base de datos.');
        }
    }
    return $pdo;
}
