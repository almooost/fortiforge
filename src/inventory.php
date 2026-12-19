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

function addTenant(PDO $db, array $input): void
{
    $statement = $db->prepare('INSERT INTO tenants (name) VALUES (:name)');
    $statement->execute(['name' => requiredText($input, 'name')]);
}

function addDevice(PDO $db, array $input): void
{
    $tenantId = filter_var($input['tenant_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($tenantId === false) {
        throw new InvalidArgumentException('Select a tenant.');
    }
    $statement = $db->prepare('INSERT INTO devices (tenant_id, name, management_url, model, firmware) VALUES (:tenant, :name, :url, :model, :firmware)');
    $statement->execute([
        'tenant' => $tenantId,
        'name' => requiredText($input, 'name'),
        'url' => managementUrl($input),
        'model' => requiredText($input, 'model'),
        'firmware' => requiredText($input, 'firmware'),
    ]);
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
