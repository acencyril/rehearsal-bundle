<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Copy;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Field\InputFormField;
use Symfony\Component\DomCrawler\Field\TextareaFormField;
use Symfony\Component\DomCrawler\Form;

/**
 * Does the same thing in two copies, before and after a change, and says what is not the same: pages, sign in, forms.
 * The version before is the model, so the application needs no test of its own. What could not be tried is said, never
 * counted as good.
 */
final class Robot
{
    private const LEAVE = '#log-?out|sign-?out|deconnexion|déconnexion|se-deconnecter|/_(profiler|wdt)#iu';
    private const DESTROY = '#delete|remove|supprim|effacer|cancel|annul|password|mot.?de.?passe#iu';

    /** @var list<string> */
    public array $differences = [];
    /** @var list<string> what no one can call good: it could not be tried */
    public array $untried = [];
    /** @var list<string> */
    public array $notes = [];
    /** @var list<string> what was sent, for -v */
    public array $sent = [];
    public int $pages = 0;
    public int $forms = 0;
    public bool $signedIn = false;
    private string $password = '';
    /** @var array<string, true> */
    private array $said = [];
    /** @var array<string, true> forms already accepted: sent again, they would meet the limits on repeated tries */
    private array $accepted = [];
    /** @var array<string, true> */
    private array $done = [];
    /** @var array<string, int> */
    private array $perKind = [];
    /** @var array<string, true> */
    private array $assets = [];
    /** @var array<string, array{string, string, string}> signature => page, form signature, label */
    private array $found = [];
    private Visitor $before;
    private Visitor $after;

    /**
     * @param list<string>          $start  pages to open even if no link leads there
     * @param array<string, string> $fill   values for fields the robot cannot guess
     * @param list<string>          $ignore beginnings of paths left out
     */
    public function __construct(private readonly SiteCopy $old, private readonly SiteCopy $new, private readonly array $start = [], private readonly array $fill = [], private readonly array $ignore = [], private readonly int $limit = 80)
    {
        $this->before = new Visitor($old->url, $old->key);
        $this->after = new Visitor($new->url, $new->key);
    }

    /** @param array{path: string, user: string, password: string}|null $login */
    public function run(?array $login): void
    {
        $this->visit(['/', ...$this->start]);
        $this->submitAll();
        if (null !== $login) {
            $this->password = $login['password'];
            if ($this->signIn($login)) {
                // signed in, the same address may show something else
                $this->done = $this->perKind = $this->found = [];
                $this->visit(['/', ...$this->start]);
                $this->submitAll();
            }
        }
        if (0 === $this->pages) {
            $this->untried[] = 'no page could be opened';
        }
    }

    /** @param list<string> $queue */
    private function visit(array $queue): void
    {
        while (null !== $path = array_shift($queue)) {
            if (isset($this->done[$path]) || $this->skipped($path)) {
                continue;
            }
            $kind = self::kind($path);
            $asked = \in_array($path, ['/', ...$this->start], true);
            if (!$asked && ($this->perKind[$kind] ?? 0) >= 3) {
                continue;
            }
            if (\count($this->done) >= $this->limit) {
                $this->untried['limit'] = sprintf('more than %d pages: the rest was not opened (--max-pages)', $this->limit);

                return;
            }
            $this->perKind[$kind] = ($this->perKind[$kind] ?? 0) + 1;
            $this->done[$path] = true;
            [$a, $b] = [$this->look($this->before, 'GET', $path), $this->look($this->after, 'GET', $path)];
            if ('/' === $path && (0 === $a['status'] || $a['status'] >= 500)) {
                throw new CopyFailed('The version before the change does not open its own home page in the copy ('.$a['status'].'). '.$this->old->lastError());
            }
            if ($a['status'] >= 400 && $a['status'] === $b['status']) {
                if ($a['status'] >= 500) {
                    $this->notes[] = $path.' was already broken before ('.$a['status'].')';
                }
                continue;
            }
            ++$this->pages;
            $this->same($path, $a, $b, $path, $path);
            if ($a['status'] !== $b['status'] || (null === $a['to']) !== (null === $b['to'])) {
                continue;
            }
            if (null !== $a['to']) {
                array_unshift($queue, $a['to']);
                continue;
            }
            foreach ($a['forms'] as $signature => $label) {
                $this->found[$signature] ??= [$path, $signature, $label];
            }
            $this->files($a, $b);
            array_push($queue, ...$a['links']);
        }
    }

    private function submitAll(): void
    {
        $forms = $this->found;
        // what destroys comes last: the rest needs what it would remove
        uasort($forms, static fn (array $x, array $y) => preg_match(self::DESTROY, $x[2]) <=> preg_match(self::DESTROY, $y[2]));
        foreach ($forms as [$path, $signature, $label]) {
            if (isset($this->accepted[$signature])) {
                continue;
            }
            $a = $this->submit($this->before, $path, $signature);
            $b = $this->submit($this->after, $path, $signature);
            if (\is_string($a)) {
                if ('password' !== $a) {
                    $this->untried[] = sprintf('form %s on %s: %s', $label, $path, $a);
                } elseif (!$this->signedIn) {
                    $this->untried['login'] = 'signing in on '.$path.' (--login='.$path.' --user=…, password in REHEARSAL_PASSWORD)';
                }
                continue;
            }
            $where = sprintf('form %s on %s', $label, $path);
            if (\is_string($b)) {
                $this->differences[] = $where.' is not there any more';
                continue;
            }
            ++$this->forms;
            $this->sent[] = $where.($a['refused'] ? ' (refused)' : '');
            if (!$this->same($where, $a, $b)) {
                continue;
            }
            if (null !== $a['to'] && !$a['refused']) {
                // the page it leads to shows what was saved
                $this->same('the page after '.$where, $this->look($this->before, 'GET', $a['to']), $this->look($this->after, 'GET', (string) $b['to']), $a['to'], (string) $b['to']);
            }
            if (!$a['refused']) {
                $this->accepted[$signature] = true;
                unset($this->untried[$signature]);
            } elseif (429 === $a['status']) {
                $this->untried[$signature] = $where.': the application limits how often it is sent (429)';
            } else {
                $this->untried[$signature] = $where.': the application refused what the robot typed, before and after ('.$a['refusal'].'). Give it good values with --fill=field=value';
            }
        }
    }

    /** @return array<string, mixed>|string what came back, or why it was not sent */
    private function submit(Visitor $browser, string $path, string $signature): array|string
    {
        $this->look($browser, 'GET', $path);
        $form = null;
        foreach (self::forms($browser->getCrawler()) as [$one, $name]) {
            if ($name === $signature) {
                $form = $one;
                break;
            }
        }
        if (null === $form) {
            return 'it was not there the second time';
        }
        if ('GET' !== $form->getMethod() && self::isSignIn($form)) {
            return 'password';
        }
        if ([] !== $why = $this->fillIn($form)) {
            return implode(', ', $why);
        }
        $page = $this->answer($browser, static fn () => $browser->submit($form));
        $page['refused'] = $page['status'] >= 400 && $page['status'] < 500;
        $page['refusal'] = 'answer '.$page['status'];
        if ('GET' !== $form->getMethod() && 200 === $page['status'] && isset($page['forms'][$signature])) {
            $page['refused'] = true;
            $page['refusal'] = 'the form came back';
        }

        return $page;
    }

    /** @param array{path: string, user: string, password: string} $login */
    private function signIn(array $login): bool
    {
        [$a, $b] = [$this->enter($this->before, $login), $this->enter($this->after, $login)];
        if (null !== $a) {
            $this->untried['login'] = 'signing in: '.$a.', in the version before the change too. Check the address, the account and the password';

            return false;
        }
        if (null !== $b) {
            unset($this->untried['login']);
            $this->differences[] = 'signing in worked before and does not any more: '.$b.$this->reason();

            return false;
        }
        unset($this->untried['login']);
        $this->signedIn = true;

        return true;
    }

    /** @param array{path: string, user: string, password: string} $login @return string|null why it failed */
    private function enter(Visitor $browser, array $login): ?string
    {
        $page = $this->look($browser, 'GET', $login['path']);
        for ($i = 0; $i < 3 && null !== $page['to']; ++$i) {
            $page = $this->look($browser, 'GET', $page['to']);
        }
        if (200 !== $page['status']) {
            return $login['path'].' answers '.$page['status'];
        }
        foreach (self::forms($browser->getCrawler()) as [$form]) {
            if (!self::isSignIn($form)) {
                continue;
            }
            $user = null;
            foreach ($form->all() as $name => $field) {
                $type = $field instanceof InputFormField ? self::type($form, $name) : '';
                if ('password' === $type) {
                    $field->setValue($login['password']);
                    break;
                }
                if (\in_array($type, ['text', 'email', 'tel', ''], true) && $field instanceof InputFormField) {
                    $user = $field;
                }
            }
            if (null === $user) {
                return 'no field for the account';
            }
            $user->setValue($login['user']);
            $page = $this->answer($browser, static fn () => $browser->submit($form));
            for ($i = 0; $i < 5 && null !== $page['to']; ++$i) {
                $page = $this->look($browser, 'GET', $page['to']);
            }
            if ($page['status'] >= 400 || 0 === $page['status']) {
                return 'the page after it answers '.$page['status'];
            }
            foreach (self::forms($browser->getCrawler()) as [$left]) {
                if (self::isSignIn($left)) {
                    return 'the sign-in form came back';
                }
            }

            return null;
        }

        return 'no sign-in form on '.$login['path'];
    }

    /** @return array<string, mixed> */
    private function look(Visitor $browser, string $method, string $path): array
    {
        return $this->answer($browser, static fn () => $browser->request($method, $path));
    }

    /** @return array{status: int, to: ?string, title: string, heading: string, text: list<string>, forms: array<string, string>, links: list<string>, files: list<string>} */
    private function answer(Visitor $browser, \Closure $do): array
    {
        $do();
        $response = $browser->getInternalResponse();
        $status = $response->getStatusCode();
        $page = ['status' => $status, 'to' => null, 'title' => '', 'heading' => '', 'text' => [], 'forms' => [], 'links' => [], 'files' => []];
        if ($status >= 300 && $status < 400) {
            $to = (string) $response->getHeader('Location');
            $page['to'] = self::inside($to, $browser->getInternalRequest()->getUri()) ?? 'elsewhere: '.parse_url($to, \PHP_URL_HOST);
            if (str_starts_with($page['to'], 'elsewhere')) {
                $page['heading'] = $page['to'];
                $page['to'] = null;
            }

            return $page;
        }
        $type = (string) $response->getHeader('Content-Type');
        if (!str_contains($type, 'html')) {
            $page['heading'] = explode(';', $type)[0];

            return $page;
        }
        $crawler = $browser->getCrawler();
        $page['title'] = $crawler->filterXPath('//title')->count() ? trim($crawler->filterXPath('//title')->first()->text('')) : '';
        $page['heading'] = implode(' | ', $crawler->filterXPath('//h1')->each(static fn (Crawler $n) => $n->text('')));
foreach ($crawler->filterXPath('//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::template) and not(ancestor::pre)]')->extract(['_text']) as $line) {
            // hours move between two visits, each copy has its own address, and a random code is never twice the same
            $line = trim((string) preg_replace(['/\s+/u', '/\b\d{1,2}:\d{2}(:\d{2})?( ?[AP]M)?\b/iu', '/127\.0\.0\.1:\d+/', '/rehearsal-[a-f0-9]{12}/', '/\b(?=[a-f-]*\d)[a-f0-9][a-f0-9-]{15,}\b/i', '/\b\d+ (s|sec|min|second|seconde|minute)s?\b/iu'], [' ', '#', '#', '#', '#', '#'], $line));
            if ('' !== $line) {
                $page['text'][] = $line;
            }
        }
        foreach (self::forms($crawler) as [$form, $signature, $label]) {
            $page['forms'][$signature] = $label;
        }
        $here = $browser->getInternalRequest()->getUri();
        foreach ($crawler->filterXPath('//a[@href]')->extract(['href']) as $href) {
            if (null !== $path = self::inside($href, $here)) {
                $page['links'][] = $path;
            }
        }
        foreach ([...$crawler->filterXPath('//script[@src]')->extract(['src']), ...$crawler->filterXPath('//link[@rel="stylesheet"]')->extract(['href'])] as $file) {
            if (null !== $path = self::inside($file, $here)) {
                $page['files'][] = $path;
            }
        }

        return $page;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private function same(string $where, array $a, array $b, ?string $pathA = null, ?string $pathB = null): bool
    {
        $found = null;
        if ($a['status'] !== $b['status']) {
            $found = sprintf('answered %d, now %s', $a['status'], 0 === $b['status'] ? 'does not answer' : $b['status']).($b['status'] >= 500 ? $this->reason() : '');
        } elseif (null !== $a['to'] && self::kind($a['to']) !== self::kind((string) $b['to'])) {
            $found = sprintf('led to %s, now leads to %s', $a['to'], $b['to'] ?? 'nothing');
        } elseif ($a['title'] !== $b['title']) {
            $found = sprintf('title was "%s", now "%s"', mb_substr($a['title'], 0, 80), mb_substr($b['title'], 0, 80));
        } elseif ($a['heading'] !== $b['heading']) {
            $found = sprintf('heading was "%s", now "%s"', mb_substr($a['heading'], 0, 80), mb_substr($b['heading'], 0, 80));
        } elseif ([] !== $gone = array_diff_key($a['forms'], $b['forms'])) {
            $found = 'form '.implode(', ', $gone).' is gone or lost a field';
        } elseif (($a['refused'] ?? false) !== ($b['refused'] ?? false)) {
            $found = ($b['refused'] ?? false) ? 'was accepted, now refused ('.$b['refusal'].')' : 'was refused, now accepted';
        } elseif (\count($a['links']) > 3 && \count($b['links']) < \count($a['links']) * 0.7) {
            $found = sprintf('had %d links, now %d', \count($a['links']), \count($b['links']));
        } elseif (null !== $pathA && null !== $pathB && $a['text'] !== $b['text']) {
            $found = $this->read($a['text'], $b['text'], $pathA, $pathB);
        }
        if (null !== $found) {
            // the same thing on the same page in another language, or on the next article, is said once
            $key = (null === $pathA ? $where : self::kind($where)).$found;
            $this->said[$key] ?? $this->differences[] = $where.' '.$found;
            $this->said[$key] = true;
        }

        return null === $found;
    }

    /**
     * What the page says. Both are opened again: a line that is not there twice (a random quote, a message shown once)
     * proves nothing.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    private function read(array $a, array $b, string $pathA, string $pathB): ?string
    {
        [$againA, $againB] = [$this->look($this->before, 'GET', $pathA)['text'], $this->look($this->after, 'GET', $pathB)['text']];
        $gone = array_values(array_unique(array_diff(array_intersect($a, $againA), $b, $againB)));
        $new = array_values(array_unique(array_diff(array_intersect($b, $againB), $a, $againA)));
        if ([] === $gone && [] === $new) {
            return null;
        }
        $show = static fn (array $lines) => '"'.mb_substr($lines[0], 0, 80).'"'.(\count($lines) > 1 ? ' and '.(\count($lines) - 1).' more' : '');

        return 'does not say the same: '.implode(', ', array_filter([[] === $gone ? '' : 'before '.$show($gone), [] === $new ? '' : 'now '.$show($new)]));
    }

    /** Scripts and styles: a page without them answers 200 and does not work. @param array<string, mixed> $a @param array<string, mixed> $b */
    private function files(array $a, array $b): void
    {
        $broken = static fn (Visitor $browser, string $file): bool => (static function () use ($browser, $file): bool {
            $browser->request('GET', $file);

            return $browser->getInternalResponse()->getStatusCode() !== 200;
        })();
        $brokenBefore = 0;
        foreach ($a['files'] as $file) {
            $brokenBefore += (int) (!isset($this->assets['a'.$file]) && $broken($this->before, $file));
            $this->assets['a'.$file] = true;
        }
        foreach ($b['files'] as $file) {
            if (isset($this->assets['b'.$file])) {
                continue;
            }
            $this->assets['b'.$file] = true;
            if ($broken($this->after, $file) && 0 === $brokenBefore) {
                $this->differences[] = 'the file '.$file.' is missing';
            }
        }
    }

    private function reason(): string
    {
        $why = $this->new->lastError();

        return '' === $why ? '' : ': '.$why;
    }

    private function skipped(string $path): bool
    {
        if (preg_match(self::LEAVE, rawurldecode($path))) {
            return true;
        }
        foreach ($this->ignore as $start) {
            if (str_starts_with($path, $start)) {
                return true;
            }
        }

        return false;
    }

    /** Two addresses of the same kind show the same page with other data: /blog/3 and /blog/4. */
    private static function kind(string $path): string
    {
        $path = explode('?', $path)[0];
        $parts = explode('/', trim($path, '/'));
        foreach ($parts as $i => $part) {
            // a language too: the forty translations of a page are one page
            if (preg_match('/\d|^[a-z]{2}([_-][A-Z][A-Za-z]{1,3})?$/', $part) || substr_count($part, '-') >= 2 || \strlen($part) > 24) {
                $parts[$i] = '#';
            }
        }

        return '/'.implode('/', $parts);
    }

    /** A path of the copy, or null when the link leads elsewhere. */
    private static function inside(string $href, string $here): ?string
    {
        $href = trim(explode('#', $href)[0]);
        if ('' === $href || preg_match('#^(mailto|tel|javascript|data|sms):#i', $href)) {
            return null;
        }
        $host = parse_url($href, \PHP_URL_HOST);
        if (\is_string($host)) {
            if ('127.0.0.1' !== $host && 'localhost' !== $host) {
                return null;
            }
            $path = (string) (parse_url($href, \PHP_URL_PATH) ?: '/');
            $query = parse_url($href, \PHP_URL_QUERY);
        } elseif (str_starts_with($href, '/')) {
            [$path, $query] = explode('?', $href, 2) + [1 => null];
        } elseif (str_starts_with($href, '?')) {
            [$path, $query] = [(string) (parse_url($here, \PHP_URL_PATH) ?: '/'), substr($href, 1)];
        } else {
            $base = (string) (parse_url($here, \PHP_URL_PATH) ?: '/');
            [$path, $query] = explode('?', substr($base, 0, (int) strrpos($base, '/') + 1).$href, 2) + [1 => null];
        }

        return $path.(null === $query || '' === $query ? '' : '?'.$query);
    }

    /** @return list<array{Form, string, string}> form, signature, label */
    private static function forms(Crawler $page): array
    {
        $out = [];
        foreach ($page->filterXPath('//form') as $node) {
            $crawler = new Crawler($node, $page->getUri());
            try {
                $button = $crawler->filterXPath('descendant-or-self::*[self::button[not(@type) or @type="submit"] or self::input[@type="submit" or @type="image"]]');
                $form = $button->count() ? $button->first()->form() : $crawler->form();
            } catch (\LogicException|\InvalidArgumentException) {
                continue;
            }
            $names = array_keys($form->all());
            sort($names);
            $action = self::kind((string) (parse_url($form->getUri(), \PHP_URL_PATH) ?: '/'));
            $label = $node instanceof \DOMElement && '' !== $node->getAttribute('name') ? '"'.$node->getAttribute('name').'"' : 'to '.$action;
            $out[] = [$form, $form->getMethod().' '.$action.' '.implode(',', array_filter($names, static fn (string $n) => !str_contains($n, 'token'))), $label];
        }

        return $out;
    }

    private static function isSignIn(Form $form): bool
    {
        $passwords = 0;
        foreach (array_keys($form->all()) as $name) {
            $passwords += (int) ('password' === self::type($form, (string) $name));
        }

        return 1 === $passwords && \count(array_filter(array_keys($form->all()), static fn ($n) => \in_array(self::type($form, (string) $n), ['text', 'email', 'tel'], true))) <= 1;
    }

    private static function node(Form $form, string $name): ?\DOMElement
    {
        foreach (['input', 'textarea', 'select'] as $tag) {
            foreach ($form->getFormNode()->getElementsByTagName($tag) as $node) {
                if ($node->getAttribute('name') === $name && 'submit' !== $node->getAttribute('type')) {
                    return $node;
                }
            }
        }

        return null;
    }

    private static function type(Form $form, string $name): string
    {
        $node = self::node($form, $name);

        return null === $node ? 'none' : ('input' === $node->tagName ? strtolower($node->getAttribute('type') ?: 'text') : $node->tagName);
    }

    /** @return list<string> what stops the form from being sent */
    private function fillIn(Form $form): array
    {
        $why = [];
        foreach ($form->all() as $name => $field) {
            $node = self::node($form, (string) $name);
            if (null === $node || $field->isDisabled()) {
                continue;
            }
            $type = self::type($form, (string) $name);
            if (isset($this->fill[$name])) {
                $field->setValue($this->fill[$name]);
                continue;
            }
            if ('password' === $type && '' !== $this->password && preg_match('/current|old|actuel|ancien/i', (string) $name)) {
                $field->setValue($this->password);
                continue;
            }
            if ($field instanceof FileFormField) {
                if ($node->hasAttribute('required')) {
                    $why[] = 'it wants a file ('.$name.')';
                }
                continue;
            }
            if ($field instanceof ChoiceFormField) {
                if ('checkbox' === $field->getType()) {
                    $node->hasAttribute('required') && $field->tick();
                } elseif (\in_array($field->getValue(), [null, '', []], true)) {
                    foreach ($field->availableOptionValues() as $value) {
                        if ('' !== $value) {
                            $field->isMultiple() ? $field->setValue([$value]) : $field->select($value);
                            break;
                        }
                    }
                }
                continue;
            }
            if ('hidden' === $type || '' !== (string) $field->getValue()) {
                continue;
            }
            if ($field instanceof TextareaFormField || $field instanceof InputFormField) {
                $field->setValue(self::value($type, (string) $name, $node));
            }
        }

        return $why;
    }

    private static function value(string $type, string $name, \DOMElement $node): string
    {
        $value = match (true) {
            'email' === $type, 1 === preg_match('/e-?mail/i', $name) => 'robot@example.com',
            'password' === $type => 'Rehearsal-2026-robot!',
            'tel' === $type, 1 === preg_match('/phone|tel(ephone)?\b/i', $name) => '0102030405',
            'url' === $type, 1 === preg_match('/website|url/i', $name) => 'https://example.com/',
            \in_array($type, ['number', 'range'], true) => $node->getAttribute('min') ?: '1',
            'date' === $type => '2030-01-15',
            'time' === $type => '10:00',
            'datetime-local' === $type => '2030-01-15T10:00',
            'month' === $type => '2030-01',
            'week' === $type => '2030-W03',
            'color' === $type => '#336699',
            1 === preg_match('/zip|postal|postcode|code_?postal/i', $name) => '75001',
            'textarea' === $type => 'Rehearsal robot: this text was typed in a copy of the site, to see whether the form still works.',
            default => 'Rehearsal robot',
        };
        if (($min = (int) $node->getAttribute('minlength')) > mb_strlen($value)) {
            $value = str_pad($value, $min, ' robot');
        }
        if (($max = (int) $node->getAttribute('maxlength')) > 0 && mb_strlen($value) > $max) {
            $value = mb_substr($value, 0, $max);
        }

        return $value;
    }
}
