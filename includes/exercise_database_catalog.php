<?php

function exerciseDatabaseCatalogPath(): string
{
    return dirname(__DIR__) . '/data/exercise-database/exercises.json';
}

function exerciseDatabaseCatalogLockPath(): string
{
    return dirname(__DIR__) . '/data/exercise-database/.exercises.lock';
}

function exerciseDatabaseCatalogReadUnlocked(): array
{
    $path = exerciseDatabaseCatalogPath();
    $contents = @file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException('Soubor katalogu cviků nelze načíst.');
    }

    try {
        $catalog = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('Soubor katalogu cviků obsahuje neplatná data.', 0, $e);
    }

    if (!is_array($catalog) || !array_is_list($catalog)) {
        throw new RuntimeException('Soubor katalogu cviků má neplatný formát.');
    }

    return $catalog;
}

function exerciseDatabaseCatalogRead(): array
{
    $lock = @fopen(exerciseDatabaseCatalogLockPath(), 'c');
    if ($lock === false) {
        throw new RuntimeException('Katalog cviků nelze uzamknout pro čtení.');
    }

    try {
        if (!flock($lock, LOCK_SH)) {
            throw new RuntimeException('Katalog cviků nelze uzamknout pro čtení.');
        }

        return exerciseDatabaseCatalogReadUnlocked();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function exerciseDatabaseCatalogMutate(callable $mutator): array
{
    $lock = @fopen(exerciseDatabaseCatalogLockPath(), 'c');
    if ($lock === false) {
        throw new RuntimeException('Katalog cviků nelze uzamknout pro úpravy.');
    }

    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Katalog cviků nelze uzamknout pro úpravy.');
        }

        $catalog = $mutator(exerciseDatabaseCatalogReadUnlocked());
        if (!is_array($catalog) || !array_is_list($catalog)) {
            throw new RuntimeException('Úprava vytvořila neplatný formát katalogu.');
        }

        $json = json_encode($catalog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $path = exerciseDatabaseCatalogPath();
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (file_put_contents($temporaryPath, $json, LOCK_EX) !== strlen($json)) {
            @unlink($temporaryPath);
            throw new RuntimeException('Změny katalogu cviků se nepodařilo uložit.');
        }

        if (!@rename($temporaryPath, $path)) {
            $written = file_put_contents($path, $json, LOCK_EX);
            @unlink($temporaryPath);
            if ($written !== strlen($json)) {
                throw new RuntimeException('Změny katalogu cviků se nepodařilo uložit.');
            }
        }

        return $catalog;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function exerciseDatabaseCatalogParseList(string $value): array
{
    $lines = preg_split('/\R/u', $value);
    if ($lines === false) {
        throw new InvalidArgumentException('Zadaný seznam má neplatné kódování.');
    }

    $items = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $item = preg_replace_callback(
            '/\\\\([\\\\rn])/',
            static fn(array $matches): string => $matches[1] === 'n'
                ? "\n"
                : ($matches[1] === 'r' ? "\r" : '\\'),
            $line
        );
        if ($item === null) {
            throw new InvalidArgumentException('Zadaný seznam má neplatné kódování.');
        }
        $items[] = $item;
    }

    return $items;
}

function exerciseDatabaseCatalogFormatList(array $items): string
{
    $escapedItems = array_map(
        static fn($item): string => str_replace(
            ['\\', "\r", "\n"],
            ['\\\\', '\\r', '\\n'],
            (string)$item
        ),
        $items
    );

    return implode("\n", $escapedItems);
}

function exerciseDatabaseCatalogParseTags(string $value): array
{
    $items = array_map('trim', explode(',', $value));
    $items = array_values(array_filter($items, static fn(string $item): bool => $item !== ''));
    foreach ($items as $item) {
        if (mb_strlen($item) > 80) {
            throw new InvalidArgumentException('Název partie nesmí být delší než 80 znaků.');
        }
    }

    return array_values(array_unique($items));
}

function exerciseDatabaseCatalogStoreImage(string $exerciseId, array $file): string
{
    if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Obrázek se nepodařilo nahrát.');
    }

    $temporaryPath = (string)($file['tmp_name'] ?? '');
    $fileSize = (int)($file['size'] ?? 0);
    if (
        $temporaryPath === ''
        || !is_uploaded_file($temporaryPath)
        || $fileSize <= 0
        || $fileSize > 12 * 1024 * 1024
    ) {
        throw new InvalidArgumentException('Obrázek je neplatný nebo větší než 12 MB.');
    }

    $imageInfo = @getimagesize($temporaryPath);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    if (
        $imageInfo === false
        || ($imageInfo['mime'] ?? '') !== 'image/jpeg'
        || $finfo->file($temporaryPath) !== 'image/jpeg'
        || (int)$imageInfo[0] < 1
        || (int)$imageInfo[1] < 1
        || (int)$imageInfo[0] > 10000
        || (int)$imageInfo[1] > 10000
    ) {
        throw new InvalidArgumentException('Nahrajte platný obrázek ve formátu JPEG.');
    }

    $directory = dirname(__DIR__) . '/data/exercise-database/images/' . $exerciseId;
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Složku pro obrázek cviku se nepodařilo vytvořit.');
    }

    $fileName = 'admin-' . bin2hex(random_bytes(8)) . '.jpg';
    if (!move_uploaded_file($temporaryPath, $directory . '/' . $fileName)) {
        throw new RuntimeException('Obrázek cviku se nepodařilo uložit.');
    }

    return $exerciseId . '/' . $fileName;
}
