<?php

declare(strict_types=1);

namespace Acencyril\RehearsalBundle\Copy;

use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\BrowserKit\Response;

/** A browser without a screen, for one copy. */
final class Visitor extends AbstractBrowser
{
    public function __construct(private readonly string $url, private readonly string $key)
    {
        parent::__construct(['HTTP_HOST' => substr($url, 7)]);
        $this->followRedirects(false);
    }

    /** @param \Symfony\Component\BrowserKit\Request $request */
    protected function doRequest(object $request): Response
    {
        // never anywhere else than the copy, whatever the page asked for
        $parts = parse_url($request->getUri());
        $target = $this->url.($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        $headers = ['X-Rehearsal-Key: '.$this->key, 'User-Agent: Rehearsal', 'Accept: text/html,*/*;q=0.8', 'Accept-Language: en', 'Connection: close', 'Origin: '.$this->url];
        if (isset($request->getServer()['HTTP_REFERER'])) {
            $headers[] = 'Referer: '.$request->getServer()['HTTP_REFERER'];
        }
        $cookies = [];
        foreach ($request->getCookies() as $name => $value) {
            $cookies[] = $name.'='.rawurlencode((string) $value);
        }
        if ([] !== $cookies) {
            $headers[] = 'Cookie: '.implode('; ', $cookies);
        }
        $body = '';
        if (!\in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            $body = $request->getContent() ?? http_build_query($request->getParameters());
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $headers[] = 'Content-Length: '.\strlen($body);
        }
        $stream = @fopen($target, 'r', false, stream_context_create(['http' => ['method' => $request->getMethod(), 'header' => $headers, 'content' => $body, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120]]));
        if (false === $stream) {
            return new Response('', 0);
        }
        $status = 0;
        $answer = [];
        foreach (stream_get_meta_data($stream)['wrapper_data'] ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) {
                [$status, $answer] = [(int) $m[1], []];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $answer[$name][] = trim($value);
            }
        }
        $text = (string) stream_get_contents($stream, 5000000);
        fclose($stream);

        return new Response($text, $status, $answer);
    }
}
