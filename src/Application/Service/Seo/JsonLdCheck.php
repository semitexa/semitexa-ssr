<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Application\Service\Seo;

/**
 * What a search engine flags in a JSON-LD graph, by path: a node with an empty
 * or missing @type, and a member whose value is null, '' or an empty list or
 * object. Such a member is not "absent" to a validator: "author": null is an
 * error on the page, where leaving author out costs nothing.
 *
 * problems() names them ($.author, $.@graph[1].@type); prune() removes them
 * and says what it removed. A top node (the graph itself, a member of its
 * @graph, or an element of a top-level list) needs a @type; a nested object
 * may omit one (an address), but one it declares must not be empty. A node
 * whose @type is empty goes with its contents, and a graph left with no node
 * is no graph.
 *
 * Shared by the SEO writer (what it stores), the page head (what it prints)
 * and the readiness audit (what it reports).
 */
final class JsonLdCheck
{
    /**
     * @param array<mixed> $graph decoded JSON-LD
     * @return list<string> one line per problem, "<path>: <what is wrong>"
     */
    public static function problems(array $graph): array
    {
        return self::prune($graph)['dropped'];
    }

    /**
     * @param array<mixed> $graph decoded JSON-LD
     * @return array{graph: array<mixed>|null, dropped: list<string>} the graph without the bad members (null when no node is left), and what went
     */
    public static function prune(array $graph): array
    {
        $dropped = [];
        if ($graph === []) {
            return ['graph' => null, 'dropped' => ['$: empty']];
        }
        if (array_is_list($graph)) {
            $kept = self::topNodes($graph, '$', $dropped);

            return ['graph' => $kept === [] ? null : $kept, 'dropped' => $dropped];
        }
        if (!array_key_exists('@graph', $graph)) {
            return ['graph' => self::topNode($graph, '$', $dropped), 'dropped' => $dropped];
        }

        // A graph wrapper: its @graph members are top nodes whatever the
        // wrapper is, and a wrapper with a @type of its own is a node too.
        $members = $graph['@graph'];
        $rest = $graph;
        unset($rest['@graph']);
        $typed = array_key_exists('@type', $rest);
        $wrapper = $typed ? self::node($rest, '$', $dropped) : self::members($rest, '$', $dropped);
        if ($typed && $wrapper === null) {
            return ['graph' => null, 'dropped' => $dropped];
        }

        $kept = null;
        if (!is_array($members) || $members === []) {
            $dropped[] = '$.@graph: ' . ($members === [] ? 'empty' : 'not a list of nodes');
        } elseif (array_is_list($members)) {
            $kept = self::topNodes($members, '$.@graph', $dropped);
            $kept = $kept === [] ? null : $kept;
        } else {
            $kept = self::topNode($members, '$.@graph', $dropped); // one node, not wrapped in a list
        }

        if ($kept === null) {
            return ['graph' => $typed ? $wrapper : null, 'dropped' => $dropped];
        }

        return ['graph' => ($wrapper ?? []) + ['@graph' => $kept], 'dropped' => $dropped];
    }

    /**
     * @param list<mixed> $nodes
     * @param list<string> $dropped
     * @return list<array<mixed>>
     */
    private static function topNodes(array $nodes, string $path, array &$dropped): array
    {
        $kept = [];
        foreach ($nodes as $i => $node) {
            $at = $path . '[' . $i . ']';
            if (!is_array($node) || array_is_list($node)) {
                $dropped[] = $at . ': not a node';
                continue;
            }
            $node = self::topNode($node, $at, $dropped);
            if ($node !== null) {
                $kept[] = $node;
            }
        }

        return $kept;
    }

    /**
     * @param array<mixed> $node
     * @param list<string> $dropped
     * @return array<mixed>|null
     */
    private static function topNode(array $node, string $path, array &$dropped): ?array
    {
        if (!array_key_exists('@type', $node)) {
            $dropped[] = $path . ': no @type';

            return null;
        }

        return self::node($node, $path, $dropped);
    }

    /**
     * An object: dropped whole when its @type is empty, else its members pruned.
     *
     * @param array<mixed> $node
     * @param list<string> $dropped
     * @return array<mixed>|null
     */
    private static function node(array $node, string $path, array &$dropped): ?array
    {
        if (array_key_exists('@type', $node) && self::emptyType($node['@type'])) {
            $dropped[] = $path . '.@type: empty';

            return null;
        }
        $kept = self::members($node, $path, $dropped);

        return $kept === [] ? null : $kept;
    }

    /**
     * @param array<mixed> $object
     * @param list<string> $dropped
     * @return array<mixed>
     */
    private static function members(array $object, string $path, array &$dropped): array
    {
        $kept = [];
        foreach ($object as $key => $value) {
            $value = self::value($value, $path . '.' . $key, $dropped);
            if ($value !== null) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    /**
     * The value with its bad parts pruned, or null when nothing worth printing is left.
     *
     * @param list<string> $dropped
     */
    private static function value(mixed $value, string $path, array &$dropped): mixed
    {
        if ($value === null) {
            $dropped[] = $path . ': null';

            return null;
        }
        if (is_string($value) && trim($value) === '') {
            $dropped[] = $path . ': empty string';

            return null;
        }
        if (!is_array($value)) {
            return $value;
        }
        if ($value === []) {
            $dropped[] = $path . ': empty';

            return null;
        }
        if (!array_is_list($value)) {
            return self::node($value, $path, $dropped);
        }

        $kept = [];
        foreach ($value as $i => $item) {
            $item = self::value($item, $path . '[' . $i . ']', $dropped);
            if ($item !== null) {
                $kept[] = $item;
            }
        }
        if ($kept === []) {
            $dropped[] = $path . ': empty once pruned';

            return null;
        }

        return $kept;
    }

    private static function emptyType(mixed $type): bool
    {
        if (is_string($type)) {
            return trim($type) === '';
        }
        if (!is_array($type) || $type === []) {
            return true;
        }
        foreach ($type as $one) {
            if (!is_string($one) || trim($one) === '') {
                return true;
            }
        }

        return false;
    }
}
