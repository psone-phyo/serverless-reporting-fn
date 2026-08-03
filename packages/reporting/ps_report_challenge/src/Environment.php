<?php

declare(strict_types=1);

function requiredEnvironmentVariable(string $name): string
{
    $value = getenv($name);

    if ($value === false || trim((string)$value) === '') {
        throw new RuntimeException("Required environment variable [{$name}] is not configured.");
    }

    return (string)$value;
}
