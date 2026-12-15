<?php

declare(strict_types=1);

namespace Semitexa\Ssr\Tests\Unit\Seo;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Ssr\Application\Service\Seo\JsonLdCheck;

/**
 * idea-jsonld-null-or-empty-value-refused: a JSON-LD graph with an empty
 * @type, or a null, '' or empty value, is named by path and pruned, never
 * printed as it came (ContentSeoHead used to print "author": null as is).
 */
final class JsonLdCheckTest extends TestCase
{
    #[Test]
    public function a_clean_graph_has_no_problem_and_is_kept_as_it_is(): void
    {
        $graph = ['@context' => 'https://schema.org', '@type' => 'Article', 'headline' => 'Hi', 'author' => ['@type' => 'Person', 'name' => 'Anna'], 'sameAs' => ['https://a.test']];

        self::assertSame([], JsonLdCheck::problems($graph));
        self::assertSame($graph, JsonLdCheck::prune($graph)['graph']);
    }

    #[Test]
    public function every_null_empty_string_and_empty_list_is_named_by_path_and_pruned(): void
    {
        $pruned = JsonLdCheck::prune(['@type' => 'Article', 'headline' => 'Hi', 'author' => null, 'image' => '', 'sameAs' => [], 'publisher' => ['@type' => 'Organization', 'logo' => ' ']]);

        self::assertSame(['$.author: null', '$.image: empty string', '$.sameAs: empty', '$.publisher.logo: empty string'], $pruned['dropped']);
        self::assertSame(['@type' => 'Article', 'headline' => 'Hi', 'publisher' => ['@type' => 'Organization']], $pruned['graph']);
    }

    #[Test]
    public function a_top_node_with_no_type_or_an_empty_one_is_no_graph(): void
    {
        self::assertSame(['graph' => null, 'dropped' => ['$.@type: empty']], JsonLdCheck::prune(['@type' => '', 'name' => 'X']));
        self::assertSame(['graph' => null, 'dropped' => ['$: no @type']], JsonLdCheck::prune(['name' => 'X']));
        self::assertSame(['$.@type: empty'], JsonLdCheck::problems(['@type' => ['Article', ''], 'name' => 'X']));
    }

    #[Test]
    public function a_nested_object_may_omit_its_type_but_not_leave_it_empty(): void
    {
        $pruned = JsonLdCheck::prune(['@type' => 'Place', 'address' => ['streetAddress' => '1 Main'], 'geo' => ['@type' => '', 'latitude' => 1]]);

        self::assertSame(['$.geo.@type: empty'], $pruned['dropped']);
        self::assertSame(['@type' => 'Place', 'address' => ['streetAddress' => '1 Main']], $pruned['graph']);
    }

    #[Test]
    public function a_graph_keeps_its_good_members_and_names_the_bad_ones(): void
    {
        $pruned = JsonLdCheck::prune(['@context' => 'https://schema.org', '@graph' => [['@type' => 'WebSite', 'url' => 'https://a.test'], ['name' => 'no type'], ['@type' => 'Organization', 'sameAs' => ['', null]]]]);

        self::assertSame(['$.@graph[1]: no @type', '$.@graph[2].sameAs[0]: empty string', '$.@graph[2].sameAs[1]: null', '$.@graph[2].sameAs: empty once pruned'], $pruned['dropped']);
        self::assertSame(['@context' => 'https://schema.org', '@graph' => [['@type' => 'WebSite', 'url' => 'https://a.test'], ['@type' => 'Organization']]], $pruned['graph']);
    }

    #[Test]
    public function a_graph_whose_every_member_goes_is_no_graph(): void
    {
        self::assertNull(JsonLdCheck::prune(['@context' => 'https://schema.org', '@graph' => [['@type' => '']]])['graph']);
        self::assertNull(JsonLdCheck::prune([['name' => 'x']])['graph']);
    }

    /** CodeRabbit, ssr#224: a graph that disappears says why. */
    #[Test]
    public function an_empty_graph_is_named_not_silently_dropped(): void
    {
        self::assertSame(['graph' => null, 'dropped' => ['$: empty']], JsonLdCheck::prune([]));
        self::assertSame(['graph' => null, 'dropped' => ['$.@graph: empty']], JsonLdCheck::prune(['@context' => 'https://schema.org', '@graph' => []]));
        self::assertSame(['graph' => null, 'dropped' => ['$.@graph: not a list of nodes']], JsonLdCheck::prune(['@graph' => 'x']));
    }

    #[Test]
    public function a_graph_given_as_one_object_is_checked_as_a_node(): void
    {
        $kept = JsonLdCheck::prune(['@context' => 'https://schema.org', '@graph' => ['@type' => 'WebSite', 'url' => '']]);

        self::assertSame(['$.@graph.url: empty string'], $kept['dropped']);
        self::assertSame(['@context' => 'https://schema.org', '@graph' => ['@type' => 'WebSite']], $kept['graph']);
        self::assertSame(['$.@graph: no @type'], JsonLdCheck::problems(['@graph' => ['name' => 'X']]));
    }

    /** CodeRabbit, ssr#224: @graph members need a @type even under a typed wrapper. */
    #[Test]
    public function graph_members_need_a_type_under_a_typed_wrapper_too(): void
    {
        $pruned = JsonLdCheck::prune(['@type' => 'WebPage', 'name' => 'P', '@graph' => [['name' => 'X'], ['@type' => 'Thing']]]);

        self::assertSame(['$.@graph[0]: no @type'], $pruned['dropped']);
        self::assertSame(['@type' => 'WebPage', 'name' => 'P', '@graph' => [['@type' => 'Thing']]], $pruned['graph']);
        self::assertSame(['@type' => 'WebPage', 'name' => 'P'], JsonLdCheck::prune(['@type' => 'WebPage', 'name' => 'P', '@graph' => [['name' => 'X']]])['graph'], 'the typed wrapper stays when its graph empties');
    }

    #[Test]
    public function zero_and_false_are_values_not_gaps(): void
    {
        $graph = ['@type' => 'Offer', 'price' => 0, 'isFamilyFriendly' => false];

        self::assertSame([], JsonLdCheck::problems($graph));
        self::assertSame($graph, JsonLdCheck::prune($graph)['graph']);
    }
}
