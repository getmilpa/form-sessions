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
use Milpa\Forms\FormHtmlRenderer;
use Milpa\WebSecurity\CsrfMiddleware;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** Per-request presentation context. Never include answers from other steps. @internal */
final readonly class FormPage
{
    /** Use upstream CSRF protection and post to the current local path. */
    private function __construct(
        private ResponseFactoryInterface $responses,
        private string $action,
        public string $csrf,
        public string $locale,
    ) {
    }

    /** Require a token from CsrfMiddleware and derive display preferences from the request. */
    public static function fromRequest(ServerRequestInterface $request, ResponseFactoryInterface $responses): ?self
    {
        $token = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
        $action = $request->getUri()->getPath();
        if (!is_string($token) || trim($token) === '' || !preg_match('~\A/(?!/)[^\x00-\x20\x7f\\\\]*\z~', $action)) {
            return null;
        }
        $locale = trim(explode(';', explode(',', $request->getHeaderLine('Accept-Language'))[0])[0]);
        return new self($responses, $action, trim($token), $locale === '' ? 'en' : $locale);
    }

    /** Render the selected step or a separate confirmation containing only controls. */
    public function show(FormDraft $draft, string $step, ?BoundOperationForm $form): ResponseInterface
    {
        $controls = self::hidden('_draft', $draft->id)
            . self::hidden('_token', $draft->token) . self::hidden('_step', $step);
        $spanish = str_starts_with(strtolower($this->locale), 'es');
        if ($form === null) {
            $submit = $spanish ? 'Confirmar' : 'Confirm';
            $html = '<form method="post" action="' . self::escape($this->action) . '">'
                . self::hidden('_csrf', $this->csrf) . $controls
                . '<button type="submit">' . $submit . '</button></form>';
        } else {
            $markup = (new FormHtmlRenderer())->render($form, $this->action, $spanish ? 'Continuar' : 'Continue');
            $html = str_replace('</form>', $controls . '</form>', $markup);
        }
        $response = $this->responses->createResponse($form?->isValid() === false ? 422 : 200)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);
        return $response;
    }

    /** Output a control with a fixed field name and an escaped value. */
    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . $name . '" value="' . self::escape($value) . '">';
    }

    /** Encode text for quoted attributes in the confirmation form. */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
