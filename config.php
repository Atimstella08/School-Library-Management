<?php
declare(strict_types=1);

const DB_HOST = '127.0.0.1';
const DB_NAME = 'school_library';
const DB_USER = 'root';
const DB_PASS = '';
const LIBRARY_NAME = 'Campus Library';

function db(): PDO
{
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo;
}

function private_ebook_directory(): string
{
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'private_library_ebooks';
}

function private_ebook_file_path(string $filename): string
{
    if (!preg_match('/\A[a-f0-9]{64}\.pdf\z/', $filename)) {
        throw new RuntimeException('Invalid e-book file name.');
    }
    return private_ebook_directory() . DIRECTORY_SEPARATOR . $filename;
}
