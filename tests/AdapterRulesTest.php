<?php

declare(strict_types=1);

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\GitLab\GitLabClient;
use FancyGit\GitLab\Tests\Support\FakeGitLab;

/*
| The rules every fancy-git adapter shares, in PHP, Node and Python: a draft is
| opened as a draft, no state means every state, and a page size is always one
| the host takes.
*/

const RULE_REF = ['provider' => 'gitlab', 'owner' => 'group', 'name' => 'app'];

/** The title `createReview($input)` sends. */
function ruleTitle(string $title, array $input): string
{
    $gitlab = new FakeGitLab([FakeGitLab::json(['id' => 1, 'iid' => 1, 'title' => $title, 'state' => 'opened', 'web_url' => 'x', 'source_branch' => 'f', 'target_branch' => 'main'], 201)]);
    $gitlab->provider()->createReview(RULE_REF, ['title' => $title, 'sourceBranch' => 'f', 'targetBranch' => 'main'] + $input);

    return json_decode((string) $gitlab->request()->getBody(), true, 512, JSON_THROW_ON_ERROR)['title'];
}

function ruleListQuery(array $query): array
{
    $gitlab = new FakeGitLab([FakeGitLab::json([])]);
    $gitlab->provider()->listReviews(RULE_REF, $query);

    return $gitlab->query();
}

test('a draft is marked in the title, which is where GitLab reads it', function (string $title) {
    expect(ruleTitle($title, ['draft' => true]))->toBe("Draft: {$title}");
})->with(['Add it', 'Drafting a plan', 'Fix the draft: list', 'WIP: Add it']);

test('a title already marked as a draft is not marked twice', function (string $title) {
    expect(ruleTitle($title, ['draft' => true]))->toBe($title);
})->with(['Draft: Add it', 'draft: add it', '[Draft] Add it', '(draft) Add it', '  Draft: Add it']);

test('a review that is not a draft keeps its title', function (array $input) {
    expect(ruleTitle('Add it', $input))->toBe('Add it');
})->with(['left out' => [[]], 'false' => [['draft' => false]], 'null' => [['draft' => null]], 'not a boolean' => [['draft' => 'false']]]);

test('no state lists reviews in every state', function (array $query) {
    expect(ruleListQuery($query))->toBe(['per_page' => '30']);
})->with(['left out' => [[]], 'null' => [['state' => null]]]);

test('open and draft list the open ones', function (string $state) {
    expect(ruleListQuery(['state' => $state]))->toBe(['state' => 'opened', 'per_page' => '30']);
})->with(['open', 'draft']);

test('a limit that is not a number is the default', function (mixed $limit) {
    expect(ruleListQuery(['state' => 'open', 'limit' => $limit])['per_page'])->toBe('30');
})->with(['text' => ['abc'], 'text after a number' => ['7x'], 'a boolean' => [true], 'NAN' => [NAN], 'an array' => [[5]]]);

test('a limit is held to what GitLab accepts', function (mixed $limit, string $perPage) {
    expect(ruleListQuery(['limit' => $limit])['per_page'])->toBe($perPage);
})->with([[INF, '100'], [500, '100'], [0, '1'], [-5, '1'], ['20', '20'], [7.9, '7']]);

test('a path cannot escape the api root', function (string $path) {
    foreach (['get', 'getAll', 'post'] as $method) {
        $gitlab = new FakeGitLab([FakeGitLab::json([])]);
        $client = new GitLabClient(token: FakeGitLab::TOKEN, http: $gitlab->guzzle());
        $e = null;
        try {
            $client->{$method}($path, []);
        } catch (GitException $e) {
        }

        expect($e)->toBeInstanceOf(GitException::class)
            ->and($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
            ->and($e->getMessage())->not->toContain('evil')
            ->and($gitlab->count())->toBe(0);
    }
})->with([
    '../x', 'projects/../../x', 'projects/%2e%2e/x', 'projects/..%2F..%2Fx', 'x?y=1', 'x#y', '/x', '//evil.example/x', 'x//y', '',
    'a trailing newline' => ["projects/1\n"], 'dots and a newline' => ["projects/..\n"],
    '@evil.example/x', 'https://evil.example/x', 'x\\y', 'x y',
]);
