<?php

declare(strict_types=1);

namespace Semitexa\Core\Http\Response;

use Semitexa\Core\Contract\LayoutRenderableInterface;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\RedirectTarget;
use Semitexa\Core\HttpResponse as CoreResponse;

class ResourceResponse implements ResourceInterface, LayoutRenderableInterface
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private string $content = '',
        private int $statusCode = HttpStatus::Ok->value,
        private array $headers = []
    ) {
    }

    /**
     * Returns this object as its own class (static), so a handler typed to its
     * resource can return the fluent call. The native type stays self: roave
     * reads a changed native return type on this open class as a break.
     *
     * @return static
     *
     * @api
     */
    public function setContent(string $content): self
    {
        $this->content = $content;
        return $this;
    }

    /** @api */
    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * @return static
     *
     * @api
     */
    public function setStatusCode(int $statusCode): self
    {
        $this->statusCode = $statusCode;
        return $this;
    }

    /** @api */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return static
     *
     * @api
     */
    public function setHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * The headers set so far.
     *
     * A response that can set a header should be able to read one back: the
     * alternative is every caller keeping its own shadow copy of what it
     * already told this object, and a shadow copy is a thing that drifts.
     * Added when the SSR shell needed to APPEND to Vary rather than overwrite
     * whatever a page had already declared.
     *
     * @return array<string, string>
     *
     * @api
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    private bool $alreadySent = false;

    /**
     * Mark this response as fully delivered to the transport.
     *
     * Used by handlers that take exclusive ownership of the raw Swoole
     * Response (e.g. SseKissHandler streams headers + chunks + end() before
     * returning). SwooleResponseEmitter sees this flag and skips its own
     * status/header/end emission — preventing a double-end SIGSEGV on the
     * same underlying Swoole Response.
     *
     * @return static
     */
    public function markAsAlreadySent(): self
    {
        $this->alreadySent = true;
        return $this;
    }

    public function isAlreadySent(): bool
    {
        return $this->alreadySent;
    }

    public function toCoreResponse(): CoreResponse
    {
        return new CoreResponse($this->content, $this->statusCode, $this->headers, $this->alreadySent);
    }

    // Redirect support
    private ?string $redirectUrl = null;
    private bool $redirectIsExternal = false;

    /**
     * Answer the request with a redirect: the one a handler uses.
     *
     * The renderer checks the target with RedirectTarget::sanitize(): a URL on
     * another host falls back to `/` unless that host is this one, a sibling of
     * the same site, localhost, or a login provider such as github.com (another site
     * your code names: setExternalRedirect()), and so
     * does a target that is not plain http(s) or a browser would rewrite. It keeps
     * the current locale, then skips rendering. setRedirect() itself checks
     * nothing: a handler that redirects to a return address from the request
     * (a `?next=`, a hidden field) must pass it through RedirectTarget::localPath()
     * first, which accepts a path on this origin only.
     *
     * @return static
     *
     * @api
     */
    public function setRedirect(string $url, int $statusCode = HttpStatus::Found->value): self
    {
        $this->redirectUrl = $url;
        $this->redirectIsExternal = false;
        $this->statusCode = $statusCode;
        return $this;
    }

    /**
     * Send the visitor to another site, one the code or the configuration names: the
     * sign-in page of an outside provider on a host of its own, a payment page.
     * setRedirect() answers `/` for a host it does not know.
     *
     * The address must never come from the request, not in part either (the host above
     * all): your visitors would be sent wherever anyone likes, under your name. What is
     * checked is its shape: an absolute https URL, or http to a development host (localhost,
     * loopback, a name under .localhost or .test), with no credentials in it and nothing a browser reads apart from PHP.
     *
     * @return static
     *
     * @throws \InvalidArgumentException it is no such address
     *
     * @api
     */
    public function setExternalRedirect(string $url, int $statusCode = HttpStatus::SeeOther->value): self
    {
        $this->setRedirect(RedirectTarget::external($url), $statusCode);
        $this->redirectIsExternal = true;
        return $this;
    }

    /** Whether the target was given to setExternalRedirect(): the renderer sends it as it is. */
    public function isRedirectExternal(): bool
    {
        return $this->redirectIsExternal;
    }

    /** @api */
    public function getRedirectUrl(): ?string
    {
        return $this->redirectUrl;
    }

    // Render pipeline hints (optional)
    private ?string $renderHandle = null;
    private ?string $layoutFrame = null;
    /** @var array<string, mixed> */
    private array $renderContext = [];
    private ?\Semitexa\Core\Http\Response\ResponseFormat $renderFormat = null;
    private ?string $rendererClass = null;

    /**
     * @return static
     *
     * @api
     */
    public function setRenderHandle(string $handle): self
    {
        $this->renderHandle = $handle;
        return $this;
    }

    /** @api */
    public function getRenderHandle(): ?string
    {
        return $this->renderHandle;
    }

    /**
     * Optional layout frame (e.g. one-column, two-columns-left) for layout-level slots.
     *
     * @return static
     */
    public function setLayoutFrame(?string $layoutFrame): self
    {
        $this->layoutFrame = $layoutFrame;
        return $this;
    }

    public function getLayoutFrame(): ?string
    {
        return $this->layoutFrame;
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return static
     */
    public function setRenderContext(array $context): self
    {
        $this->renderContext = $context;
        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getRenderContext(): array
    {
        return $this->renderContext;
    }

    /**
     * Alias for setRenderContext for convenience
     *
     * @param array<string, mixed> $context
     *
     * @return static
     *
     * @api
     */
    public function setContext(array $context): self
    {
        return $this->setRenderContext($context);
    }

    /**
     * Alias for getRenderContext for convenience
     */
    /**
     * @return array<string, mixed>
     *
     * @api
     */
    public function getContext(): array
    {
        return $this->getRenderContext();
    }

    /** @return static */
    public function setRenderFormat(?\Semitexa\Core\Http\Response\ResponseFormat $format): self
    {
        $this->renderFormat = $format;
        return $this;
    }

    public function getRenderFormat(): ?\Semitexa\Core\Http\Response\ResponseFormat
    {
        return $this->renderFormat;
    }

    /** @return static */
    public function setRendererClass(?string $rendererClass): self
    {
        $this->rendererClass = $rendererClass;
        return $this;
    }

    public function getRendererClass(): ?string
    {
        return $this->rendererClass;
    }
}

