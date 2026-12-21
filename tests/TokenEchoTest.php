<?php

declare(strict_types=1);

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\GitLab\GitLabClient;
use FancyGit\GitLab\Tests\Support\FakeGitLab;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/*
| A server, or a proxy in front of it, that echoes the request's credential back
| must not get it into an exception message. The token here has no recognisable
| shape, so fancy-git's generic redaction (which knows `glpat-`) cannot stand in
| for the adapter's own scrub of the exact token it holds. The Python twin
| (fancy-git-gitlab-py) holds the same cases.
*/

const GLE_TOKEN = 'Zq7Lm2Vx9Pw4-opaque';

function gleCaught(callable $call): GitException
{
    try {
        $call();
    } catch (GitException $e) {
        return $e;
    }
    throw new RuntimeException('Expected a GitException, and none was thrown.');
}

function gleClient(FakeGitLab $gitlab): GitLabClient
{
    return new GitLabClient(token: GLE_TOKEN, http: $gitlab->guzzle());
}

test('an error body that echoes the token is scrubbed', function (array $body, int $status) {
    $gitlab = new FakeGitLab([FakeGitLab::json($body, $status)]);

    $e = gleCaught(fn () => gleClient($gitlab)->post('projects', ['name' => 'x']));

    expect($e->getMessage())->not->toContain(GLE_TOKEN)
        ->and($e->getMessage())->toContain('[REDACTED]');
})->with([
    'message' => [['message' => 'bad token '.GLE_TOKEN], 401],
    'message list' => [['message' => ['token' => ['is '.GLE_TOKEN]]], 400],
    'error_description' => [['error_description' => 'saw '.GLE_TOKEN], 403],
    'error' => [['error' => GLE_TOKEN.GLE_TOKEN], 429],
]);

test('no prefix of the token survives the 500-character cut', function () {
    $gitlab = new FakeGitLab([FakeGitLab::json(['message' => str_repeat('x', 495).GLE_TOKEN], 401)]);

    expect(gleCaught(fn () => gleClient($gitlab)->post('projects', []))->getMessage())->not->toContain('Zq7Lm');
});

test('a network failure that names the token is scrubbed', function () {
    $gitlab = new FakeGitLab([new ConnectException('proxy refused PRIVATE-TOKEN: '.GLE_TOKEN, new Request('POST', 'https://gitlab.com/api/v4/projects'))]);

    $e = gleCaught(fn () => gleClient($gitlab)->post('projects', []));

    expect($e->getPrevious())->toBeNull()
        ->and($e->getMessage())->not->toContain(GLE_TOKEN);
});

test('a non-JSON answer whose Content-Type echoes the token is scrubbed', function () {
    $gitlab = new FakeGitLab([new Response(200, ['Content-Type' => 'text/html; t='.GLE_TOKEN], '<html>')]);

    expect(gleCaught(fn () => gleClient($gitlab)->get('projects'))->getMessage())->not->toContain(GLE_TOKEN);
});

test('a token with a trailing newline is refused without echoing it', function () {
    // PCRE's `$` matches before a final newline, so `/^[\x21-\x7E]+$/` let
    // "token\n" through to the PSR-7 header check, whose exception quotes it.
    $gitlab = new FakeGitLab([FakeGitLab::json([])]);

    $e = gleCaught(fn () => (new GitLabClient(token: GLE_TOKEN."\n", http: $gitlab->guzzle()))->get('projects'));

    expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and($e->getMessage())->not->toContain(GLE_TOKEN)
        ->and(count($gitlab->history))->toBe(0);
});
