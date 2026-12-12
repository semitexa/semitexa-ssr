<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service;

use Semitexa\Core\Exception\NotFoundException;

/**
 * The 404 of the public hug fallback (`/__semitexa_hug`). Its message names
 * what was asked for, which helps a developer, but every name in it came from
 * the query string: one that is not an identifier (a page handle, a slot or
 * instance id, a deferred request id) is not repeated back to the caller.
 */
final class HugNotFound
{
    private const IDENTIFIER = '/^[A-Za-z0-9][A-Za-z0-9_.:\/-]{0,127}$/D';

    /** @param string|list<string> $asked */
    public static function of(string $entity, string|array $asked): NotFoundException
    {
        $names = is_array($asked) ? $asked : [$asked];
        if ($names === []) {
            return new NotFoundException($entity, '(empty)');
        }
        foreach ($names as $name) {
            if (preg_match(self::IDENTIFIER, $name) !== 1) {
                return new NotFoundException($entity, '(not an identifier)');
            }
        }

        return new NotFoundException($entity, implode(', ', $names));
    }
}
