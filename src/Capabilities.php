<?php

declare(strict_types=1);

namespace Semitexa\Core;

use Semitexa\Core\Attribute\Capability;

/**
 * What this package offers, for the capability catalog.
 *
 * The first entry is degenerate, and deliberately so. Every other declaration answers
 * "you could be missing this"; nobody misses the runtime, because nothing else
 * in the framework loads without it. It is written anyway so that the catalog
 * has no silent hole for a reader to interpret — an absent package reads as an
 * oversight, and the reader cannot tell which absences were decided.
 *
 * Nothing reads this at runtime.
 */
#[Capability(
    id: 'core.framework',
    summary: 'The runtime every other package builds on: attribute discovery, the two-tier container, routing, events and the console kernel.',
    useWhen: 'Always. It is the floor of a Semitexa project rather than a choice made within one.',
    avoidWhen: 'Never, in a Semitexa project. Listed for completeness, not because the decision is live.',
    replaces: [
        'a container and a route table wired by hand in a bootstrap file',
        'a service locator resolving dependencies at the call site',
    ],
)]
#[Capability(
    id: 'validation.not-blank',
    summary: 'validateNotBlank() refuses null, an empty string, a string of only whitespace (Unicode spaces such as U+00A0 included) and an empty array.',
    useWhen: 'A text field must be filled: a name, a title, a message. A non-nullable string is never null, so validateRequired() cannot fail on it.',
    avoidWhen: 'The field may be left empty (validateOptional() or a nullable property), or the value is not text: validateRequired() is the null check for an int, a bool or an object.',
    replaces: [
        'validateRequired() on a non-nullable string property',
        "trim(\$value) === '' checked by hand",
    ],
    usage: "\$this->validateNotBlank(\$errors, 'name', \$this->name);",
)]
#[Capability(
    id: 'http.client',
    summary: 'One client for the HTTP calls your code makes: timeouts, retries, the certificate check and what may reach a log are decided once, and FakeHttpClient answers in a test.',
    useWhen: 'Your code calls an external API over HTTP: a payment provider, a map, exchange rates, a partner.',
    avoidWhen: 'A package makes that call for you: a language model (llm.providers), an email (mail.outbound), your own events sent to subscribers (webhooks.outbound).',
    replaces: [
        'curl_init() or file_get_contents() on a URL, whose hooked form in the server checks no host name of a certificate',
        'an HTTP library added to composer.json for a few calls',
    ],
    usage: <<<'USAGE'
        use Semitexa\Core\Attribute\InjectAsReadonly;
        use Semitexa\Core\Http\Client\{FakeHttpClient, HttpCallOptions, HttpClientInterface, HttpResponse, RetryPolicy};

        #[InjectAsReadonly]
        protected HttpClientInterface $http;

        $response = $this->http->get('https://api.example.com/rates', ['Accept' => 'application/json'],
            new HttpCallOptions(timeout: 10, retry: RetryPolicy::idempotent(3)));
        // Every status comes back as a response; HttpTransportException means that none came.
        $rates = $response->isSuccessful() ? $response->json() : null;

        // In a test, in place of the injected client:
        $http = (new FakeHttpClient())->when('GET', '#/rates$#', HttpResponse::make(200, '{"EUR":45}'));
        USAGE,
)]
final class Capabilities
{
}
