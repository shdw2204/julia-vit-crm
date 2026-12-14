<?php

declare(strict_types=1);

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

final class AssetVersion implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        if (!str_starts_with($response->getHeaderLine('Content-Type'), 'text/html')) {
            return;
        }
        $html = $response->getBody();
        if (!is_string($html) || !str_contains($html, 'assets/')) {
            return;
        }
        $prefix = preg_quote(base_url('assets/'), '~');
        $pattern = '~<(?:script|link)\b[^>]*?\s(?:src|href)=["\x27]'.$prefix.'([a-zA-Z0-9_/-]+\.(?:css|js))(?=["\x27])~i';
        $versions = [];
        $response->setBody(preg_replace_callback($pattern, static function ($match) use (&$versions) {
            $file = FCPATH.'assets/'.$match[1];
            if (!is_file($file)) return $match[0];
            $versions[$file] ??= substr(hash_file('sha256', $file), 0, 16);
            return $match[0].'?v='.$versions[$file];
        }, $html) ?? $html);
    }
}
