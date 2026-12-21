<?php

/**
 * This file is part of milpa/form-sessions.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/form-sessions
 */

declare(strict_types=1);

namespace Milpa\FormSessions;

use Milpa\Forms\BoundOperationForm;
use Milpa\Forms\OperationFormBinder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** PSR-15 endpoint for one flow. Mount behind an explicit route, session and CSRF middleware. */
final readonly class FormSessionHandler implements RequestHandlerInterface
{
    /** @var \Closure(array<string, array<string, mixed>>, string): ResponseInterface */
    private \Closure $onCommit;

    /** @var \Closure(ServerRequestInterface): mixed */
    private \Closure $owner;

    /**
     * Inject a callback that receives only validated values by step and the immutable draft ID.
     *
     * @param callable(array<string, array<string, mixed>>, string): ResponseInterface $onCommit
     * @param null|callable(ServerRequestInterface): mixed                             $ownerScope Trusted application identity
     */
    public function __construct(
        private FormFlow $flow,
        private FormSessionStoreInterface $store,
        private ResponseFactoryInterface $responses,
        callable $onCommit,
        ?callable $ownerScope = null,
        private OperationFormBinder $binder = new OperationFormBinder(),
    ) {
        $this->onCommit = \Closure::fromCallable($onCommit);
        $this->owner = $ownerScope === null
            ? static fn (ServerRequestInterface $request): mixed => $request->getAttribute('milpa.session_id')
            : \Closure::fromCallable($ownerScope);
    }

    /** Reserve before dispatch. Business exceptions must never become a navigation conflict. */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if (!in_array($method, ['GET', 'POST'], true)) {
            return $this->responses->createResponse(405)->withHeader('Allow', 'GET, POST');
        }
        $owner = ($this->owner)($request);
        $page = FormPage::fromRequest($request, $this->responses);
        if (!is_string($owner) || $page === null) {
            return $this->responses->createResponse(403);
        }
        try {
            if ($method === 'GET') {
                return $this->visit($request, $owner, $page);
            }
            $result = $this->submit($request, $owner, $page);
        } catch (FormSessionConflict) {
            return $this->responses->createResponse(409);
        }
        if ($result instanceof ResponseInterface) {
            return $result;
        }
        return $this->commit($result[0], $result[1]);
    }

    /** Only a fresh GET without navigation controls may start a draft. */
    private function visit(ServerRequestInterface $request, string $owner, FormPage $page): ResponseInterface
    {
        $query = $request->getQueryParams();
        if (array_key_exists('_token', $query)) {
            throw new FormSessionConflict();
        }
        if (!array_key_exists('_draft', $query) && !array_key_exists('_step', $query)) {
            $draft = $this->store->start($this->flow, $owner);
            return $this->display($page, $draft, $this->flow->next($draft));
        }
        if (!is_string($query['_draft'] ?? null)) {
            throw new FormSessionConflict();
        }
        $draft = $this->store->read($this->flow->id, $owner, $query['_draft']);
        $step = $query['_step'] ?? $this->flow->next($draft);
        if (!is_string($step)) {
            throw new FormSessionConflict();
        }
        $this->flow->prefix($draft, $step);
        return $this->display($page, $draft, $step);
    }

    /** Prefill only the step explicitly opened for editing. */
    private function display(FormPage $page, FormDraft $draft, string $step): ResponseInterface
    {
        if ($step === '@commit') {
            return $page->show($draft, $step, null);
        }
        $definition = $this->flow->step($step);
        try {
            $values = $definition->inputs($draft->steps[$step] ?? []);
        } catch (InvalidFieldValue $invalid) {
            return $page->show($draft, $step, $invalid->view($page, $this->binder));
        }
        $form = $this->binder->initialView($definition->operation, $values, $page->csrf, $page->locale);
        return $page->show($draft, $step, $form);
    }

    /**
     * Bind every retained step against its current schema, including on the final POST.
     *
     * @return ResponseInterface|array{FormDraft, array<string, array<string, mixed>>}
     */
    private function submit(ServerRequestInterface $request, string $owner, FormPage $page): ResponseInterface|array
    {
        $post = FormSubmission::parse($request);
        $draft = $this->store->read($this->flow->id, $owner, $post->id);
        try {
            return $this->validate($request, $post, $draft, $page);
        } catch (InvalidFieldValue $invalid) {
            return $page->show($draft, $invalid->step->name, $invalid->view($page, $this->binder));
        }
    }

    /**
     * Give the binder only the checked fields belonging to this step.
     *
     * @param array<string, scalar> $raw
     */
    private function bind(FormStep $step, array $raw, ServerRequestInterface $request, string $locale): BoundOperationForm
    {
        return $this->binder->bindRequest(
            $step->operation,
            $request->withParsedBody($step->inputs($raw)),
            $locale,
        );
    }

    /**
     * Build the next revision from raw inputs and return only validated values to the caller.
     *
     * @return ResponseInterface|array{FormDraft, array<string, array<string, mixed>>}
     */
    private function validate(ServerRequestInterface $request, FormSubmission $post, FormDraft $draft, FormPage $page): ResponseInterface|array
    {
        $steps = $post->candidate($this->flow, $draft);
        if (strlen(FormDraft::encode($steps)) > $this->flow->maxBytes) {
            return $this->responses->createResponse(413);
        }

        $values = [];
        foreach ($steps as $name => $raw) {
            $bound = $this->bind($this->flow->step($name), $raw, $request, $page->locale);
            if (!$bound->isValid()) {
                return $page->show($draft, $name, $bound);
            }
            $values[$name] = $bound->values;
        }

        if ($post->step === '@commit') {
            return [$this->store->claim($draft), $values];
        }
        $updated = $this->store->save($draft, $steps);
        return $this->display($page, $updated, $this->flow->next($updated));
    }

    /**
     * Enforce the callback return type before marking the effect successful.
     *
     * @param array<string, array<string, mixed>> $values
     */
    private function invoke(array $values, string $draftId): ResponseInterface
    {
        return ($this->onCommit)($values, $draftId);
    }

    /**
     * Run once outside the transaction. A failed settlement leaves the claim consumed.
     *
     * @param array<string, array<string, mixed>> $values
     */
    private function commit(FormDraft $claim, array $values): ResponseInterface
    {
        try {
            $response = $this->invoke($values, $claim->id);
        } catch (\Throwable $failure) {
            $this->store->finish($claim, false);
            throw $failure;
        }
        $this->store->finish($claim, true);
        return $response;
    }
}
