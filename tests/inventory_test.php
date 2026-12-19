<?php
declare(strict_types=1);
require __DIR__ . '/../src/inventory.php';

function expectInvalid(callable $fn): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $exception) {
        return;
    }
    throw new RuntimeException('Expected an invalid argument.');
}

if (requiredText(['name' => ' A '], 'name') !== 'A') {
    throw new RuntimeException('Text should be trimmed.');
}
expectInvalid(fn() => requiredText(['name' => '  '], 'name'));
expectInvalid(fn() => requiredText(['name' => str_repeat('x', 121)], 'name'));
expectInvalid(fn() => requiredText(['name' => []], 'name'));
if (managementUrl(['management_url' => 'https://firewall.example:8443']) !== 'https://firewall.example:8443') {
    throw new RuntimeException('Valid HTTPS URL rejected.');
}
foreach (['http://firewall.example', 'https://user:password@firewall.example', 'https://firewall.example/?token=secret', 'https://firewall.example/#secret'] as $url) {
    expectInvalid(fn() => managementUrl(['management_url' => $url]));
}
if (h('<script>"') !== '&lt;script&gt;&quot;') {
    throw new RuntimeException('HTML was not escaped.');
}
echo "Inventory validation passed.\n";
