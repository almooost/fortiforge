<?php
declare(strict_types=1);

function db(): PDO
{
    $host = getenv('POSTGRES_HOST');
    $name = getenv('POSTGRES_DB');
    $user = getenv('POSTGRES_USER');
    $password = getenv('POSTGRES_PASSWORD');
    if (!$host || !$name || !$user || !$password) {
        throw new RuntimeException('Database configuration is missing.');
    }
    return new PDO("pgsql:host=$host;dbname=$name", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function transactional(PDO $db, callable $work): mixed
{
    if ($db->inTransaction()) {
        return $work();
    }
    $db->beginTransaction();
    try {
        $result = $work();
        $db->commit();
        return $result;
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function requiredText(array $input, string $key, int $max = 120): string
{
    $value = $input[$key] ?? null;
    if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > $max) {
        throw new InvalidArgumentException("Invalid $key.");
    }
    return trim($value);
}

function managementUrl(array $input): string
{
    $url = requiredText($input, 'management_url', 2048);
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
        || strtolower($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])) {
        throw new InvalidArgumentException('Management URL must be an HTTPS URL without credentials, query or fragment.');
    }
    return $url;
}

function addTenant(PDO $db, array $input): int
{
    $statement = $db->prepare('INSERT INTO tenants (name) VALUES (:name) RETURNING id');
    $statement->execute(['name' => requiredText($input, 'name')]);
    return (int) $statement->fetchColumn();
}

function addDevice(PDO $db, array $input): int
{
    $tenantId = filter_var($input['tenant_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($tenantId === false) {
        throw new InvalidArgumentException('Select a tenant.');
    }
    $statement = $db->prepare('INSERT INTO devices (tenant_id, name, management_url, model, firmware) VALUES (:tenant, :name, :url, :model, :firmware) RETURNING id');
    $statement->execute([
        'tenant' => $tenantId,
        'name' => requiredText($input, 'name'),
        'url' => managementUrl($input),
        'model' => requiredText($input, 'model'),
        'firmware' => requiredText($input, 'firmware'),
    ]);
    return (int) $statement->fetchColumn();
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
