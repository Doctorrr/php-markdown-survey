<?php

declare(strict_types=1);

namespace MarkSurvey;

use MarkSurvey\Http\Request;
use MarkSurvey\Http\Response;
use MarkSurvey\I18n\Translator;
use MarkSurvey\Notify\Dispatcher;
use MarkSurvey\Parser\ParseException;
use MarkSurvey\Parser\Survey;
use MarkSurvey\Parser\SurveyParser;
use MarkSurvey\Parser\SurveyRepository;
use MarkSurvey\Render\Analytics;
use MarkSurvey\Render\Brand;
use MarkSurvey\Render\FormRenderer;
use MarkSurvey\Render\Html;
use MarkSurvey\Render\Markdown;
use MarkSurvey\Render\PageRenderer;
use MarkSurvey\Security\AnswerValidator;
use MarkSurvey\Security\ClientIp;
use MarkSurvey\Security\Csrf;
use MarkSurvey\Security\RateLimiter;
use MarkSurvey\Security\Sanitizer;
use MarkSurvey\Security\Secret;
use MarkSurvey\Storage\Database;
use MarkSurvey\Storage\ResponseStore;

/** Request handling: routing, showing a survey, autosave and submission. */
final class App
{
    private readonly Log $log;
    private readonly string $nonce;
    private readonly Analytics $analytics;

    public function __construct(private readonly Config $config)
    {
        $this->log = new Log($config->dataDir() . '/app.log');
        $this->nonce = bin2hex(random_bytes(16));
        $this->analytics = new Analytics(
            (string) $config->get('analytics.code', ''),
            (array) $config->get('analytics.hosts', []),
        );
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->route($request);
        } catch (\Throwable $e) {
            $this->log->write('error', $e::class . ': ' . $e->getMessage() . ' at '
                . basename($e->getFile()) . ':' . $e->getLine());
            $t = $this->translator((string) $this->config->get('default_locale', 'en'));
            $response = $this->isAutosave($request)
                ? Response::json(503, ['ok' => false])
                : $this->message($request, $t, 503, 'unavailable_title', 'unavailable_text');
        }
        $response->headers += [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => $this->analytics->policy($this->nonce),
        ];
        return $response;
    }

    private function route(Request $request): Response
    {
        $default = $this->translator((string) $this->config->get('default_locale', 'en'));
        if (!in_array($request->method, ['GET', 'HEAD', 'POST'], true)) {
            $response = $this->message($request, $default, 405, 'not_found_title', 'not_found_text');
            $response->headers['Allow'] = 'GET, HEAD, POST';
            return $response;
        }
        $name = trim($request->path, '/');
        if ($name === '') {
            $home = (string) $this->config->get('default_survey', '');
            return $home === ''
                ? $this->message($request, $default, 404, 'not_found_title', 'not_found_text')
                : Response::redirect($request->baseUrl . '/' . rawurlencode($home) . '/');
        }
        $surveys = new SurveyRepository(
            (string) $this->config->get('surveys_dir', $this->config->root . '/surveys'),
            $default->locale,
        );
        $locales = $surveys->locales($name);
        $requested = is_string($request->query['lang'] ?? null) ? $request->query['lang'] : null;
        $locale = $surveys->choose($locales, $requested);
        if ($locale === null) {
            return $this->message($request, $default, 404, 'not_found_title', 'not_found_text');
        }
        if ($request->method !== 'POST' && $request->path !== "/{$name}/") {
            $query = $requested === $locale ? '?lang=' . $locale : '';
            return Response::redirect("{$request->baseUrl}/{$name}/{$query}");
        }
        try {
            $survey = $surveys->load($locales[$locale]);
        } catch (ParseException $e) {
            throw new \RuntimeException(basename($locales[$locale]) . ': ' . $e->getMessage(), 0, $e);
        }
        $t = $this->translator($locale);
        if ($request->method === 'POST') {
            return $this->post($request, $name, $survey, $t, array_keys($locales));
        }
        if (isset($request->query['done'])) {
            return $this->thanks($request, $name, $survey, $t);
        }
        return $this->form($request, $name, $survey, $t, array_keys($locales));
    }

    /** @param list<string> $locales */
    private function post(Request $request, string $name, Survey $survey, Translator $t, array $locales): Response
    {
        $autosave = $this->isAutosave($request);
        if ((int) $request->serverString('CONTENT_LENGTH') > (int) $this->config->get('limits.body_bytes', 262144)) {
            return $this->reject($request, $name, $survey, $t, $locales, 413, $t->get('err_large'), []);
        }
        $db = Database::connect($this->config);
        $secret = Secret::load($this->config->dataDir());

        // Rate limiting runs first, so forged and invalid requests use up the allowance too.
        $scope = $autosave ? 'autosave' : 'submit';
        $wait = new RateLimiter($db, $secret)->hit(
            $scope,
            $this->clientIp($request),
            (int) $this->config->get("rate_limit.{$scope}.max"),
            (int) $this->config->get("rate_limit.{$scope}.window"),
            time(),
        );
        $validator = $this->validator($t);
        $answers = $validator->answers($survey, $request->post, $autosave);
        $errors = $validator->errors;
        if ($wait > 0) {
            $message = $t->get('err_rate', ['n' => $wait]);
            $response = $this->reject($request, $name, $survey, $t, $locales, 429, $message, $answers);
            $response->headers['Retry-After'] = (string) $wait;
            return $response;
        }
        $session = is_string($request->cookies[Csrf::COOKIE] ?? null) ? $request->cookies[Csrf::COOKIE] : '';
        $token = $request->postString('_token');
        $valid = $this->csrf($secret)->check($request->postString('_csrf'), $session, $name, time())
            && Csrf::isSessionId($token);
        if (!$valid) {
            return $this->reject($request, $name, $survey, $t, $locales, 403, $t->get('err_csrf'), $answers);
        }
        // Bots get the same reply as people, but nothing is stored.
        $bot = ($request->post[SurveyParser::HONEYPOT] ?? '') !== '';

        if ($autosave) {
            $consentMissing = $this->config->get('autosave_requires_consent', false)
                && !$this->hasConsent($survey, $answers);
            $meaningful = array_filter($answers, static fn (mixed $v): bool => $v !== true) !== [];
            if ($bot || $consentMissing || !$meaningful || !$this->config->get('autosave', true)) {
                return Response::json(200, ['ok' => true, 'completed' => false]);
            }
            $saved = new ResponseStore($db, $secret)->saveDraft($name, $survey, $t, $token, $answers);
            return Response::json(200, ['ok' => true, 'completed' => !$saved]);
        }
        if ($errors !== []) {
            return $this->form($request, $name, $survey, $t, $locales, 422, $answers, $errors);
        }
        $done = Response::redirect($this->url($request, $name, $t->locale) . '&done=1');
        if ($bot) {
            return $done;
        }
        $id = new ResponseStore($db, $secret)->submit(
            $name,
            $survey,
            $t,
            $token,
            $answers,
            (bool) $this->config->get('match_by_email', true),
        );
        // A notification problem must never lose or fail a saved response.
        try {
            $dispatcher = new Dispatcher($this->config, $db, $this->log);
            $dispatcher->enqueue($id);
            $done->afterSend = $dispatcher->start(...);
        } catch (\Throwable $e) {
            $this->log->write('error', 'Cannot queue notifications: ' . $e->getMessage());
        }
        return $done;
    }

    /**
     * @param list<string>        $locales
     * @param array<string,mixed> $answers
     */
    private function reject(
        Request $request,
        string $name,
        Survey $survey,
        Translator $t,
        array $locales,
        int $status,
        string $message,
        array $answers,
    ): Response {
        return $this->isAutosave($request)
            ? Response::json($status, ['ok' => false, 'error' => $message])
            : $this->form($request, $name, $survey, $t, $locales, $status, $answers, ['' => $message]);
    }

    /**
     * @param list<string>         $locales
     * @param array<string,mixed>  $answers
     * @param array<string,string> $errors
     */
    private function form(
        Request $request,
        string $name,
        Survey $survey,
        Translator $t,
        array $locales,
        int $status = 200,
        array $answers = [],
        array $errors = [],
    ): Response {
        $session = $request->cookies[Csrf::COOKIE] ?? '';
        $newSession = null;
        if (!is_string($session) || !Csrf::isSessionId($session)) {
            $session = $newSession = bin2hex(random_bytes(16));
        }
        $csrf = $this->csrf(Secret::load($this->config->dataDir()))->issue($session, $name, time());
        $token = $request->postString('_token');
        if (!Csrf::isSessionId($token)) {
            $token = bin2hex(random_bytes(16));
        }
        $markdown = $this->markdown($request);
        $renderer = new FormRenderer(
            $markdown,
            $t,
            (int) $this->config->get('limits.text', 255),
            (int) $this->config->get('limits.textarea', 1500),
            (int) $this->config->get('limits.links', 10),
        );
        $html = $renderer->form(
            $survey,
            $name,
            $this->url($request, $name, $t->locale),
            $csrf,
            $token,
            $answers,
            $errors,
            (bool) $this->config->get('autosave', true),
            (bool) $this->config->get('form.clear_button', true),
        );
        $links = [];
        foreach ($locales as $locale) {
            $links[$locale] = $this->url($request, $name, $locale);
        }
        $title = $errors === [] ? $survey->title : $t->get('errors_title') . ': ' . $survey->title;
        $page = $this->pages($request, $t, $markdown)->page($title, $html, $links, $survey->description, true);
        return new Response($status, $page, [], $newSession);
    }

    private function thanks(Request $request, string $name, Survey $survey, Translator $t): Response
    {
        $markdown = $this->markdown($request);
        $body = $survey->thanks === ''
            ? '<p>' . Html::e($t->get('thanks_text')) . '</p>'
            : $markdown->block($survey->thanks);
        $edit = $this->config->get('form.edit_link', true)
            ? '<p class="mt-4"><a href="' . Html::e($this->url($request, $name, $t->locale)) . '">'
                . Html::e($t->get('back')) . '</a></p>'
            : '';
        $html = '<div class="ms-intro"><h1>' . Html::e($t->get('thanks_title')) . '</h1>' . $body . $edit . '</div>';
        return new Response(200, $this->pages($request, $t, $markdown)->page($t->get('thanks_title'), $html));
    }

    private function message(Request $request, Translator $t, int $status, string $title, string $text): Response
    {
        $html = '<div class="ms-intro"><h1>' . Html::e($t->get($title)) . '</h1><p>' . Html::e($t->get($text)) . '</p></div>';
        $page = $this->pages($request, $t, $this->markdown($request))->page($t->get($title), $html);
        return new Response($status, $page);
    }

    private function pages(Request $request, Translator $t, Markdown $markdown): PageRenderer
    {
        return new PageRenderer(
            Brand::load($this->config->root . '/brand.json'),
            $markdown,
            $t,
            $this->config->root,
            $request->baseUrl,
            $this->nonce,
            (string) $this->config->get('webmcp_origin_trial_token', ''),
            $this->analytics,
        );
    }

    private function markdown(Request $request): Markdown
    {
        return new Markdown(
            $this->config->root,
            $request->baseUrl,
            fn (string $problem) => $this->log->write('warning', $problem),
        );
    }

    private function validator(Translator $t): AnswerValidator
    {
        return new AnswerValidator(
            new Sanitizer((array) $this->config->get('sanitize', [])),
            $t,
            (int) $this->config->get('limits.text', 255),
            (int) $this->config->get('limits.textarea', 1500),
            (int) $this->config->get('limits.links', 10),
        );
    }

    /** @param array<string,mixed> $answers */
    private function hasConsent(Survey $survey, array $answers): bool
    {
        foreach ($survey->fields() as $key => $field) {
            if ($field->type === 'consent' && ($answers[$key] ?? false) !== true) {
                return false;
            }
        }
        return true;
    }

    private function clientIp(Request $request): string
    {
        return ClientIp::resolve(
            $request->serverString('REMOTE_ADDR'),
            $request->serverString('HTTP_X_FORWARDED_FOR'),
            (array) $this->config->get('trusted_proxies', []),
        );
    }

    private function csrf(string $secret): Csrf
    {
        return new Csrf($secret, (int) $this->config->get('csrf_ttl', 86400));
    }

    private function isAutosave(Request $request): bool
    {
        return $request->method === 'POST' && $request->postString('_action') === 'autosave';
    }

    private function url(Request $request, string $name, string $locale): string
    {
        return "{$request->baseUrl}/{$name}/?lang={$locale}";
    }

    private function translator(string $locale): Translator
    {
        return new Translator($this->config->root . '/lang', $locale);
    }
}
