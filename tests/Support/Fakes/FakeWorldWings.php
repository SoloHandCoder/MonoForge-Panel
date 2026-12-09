<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Support\Fakes;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * An in-memory server filesystem behind fake Wings endpoints for the world upload and download
 * tests: the file API (with folder renames, compress to .zip and decompress), the server state
 * and power actions, commands, backups and the signed download link (with Range support, which
 * can be switched off to act like a Wings that ignores it).
 */
final class FakeWorldWings
{
    /** @var array<string, string> path => contents */
    public array $files = [];

    /** @var array<string, true> */
    public array $directories = ['' => true];

    /** @var array<string, string> path => ISO time reported as modified */
    public array $modified = [];

    /** @var list<array{method: string, url: string, data: array<mixed>}> */
    public array $requests = [];

    /** @var list<string> */
    public array $commands = [];

    /** @var list<string> */
    public array $power = [];

    public string $state = 'offline';

    /** How many state reads a stop takes before the server is offline. */
    public int $stopTakes = 1;

    public bool $honourRange = true;

    /** @var list<array{headers: array<string, list<string>>, path: string}> */
    public array $downloads = [];

    private int $stopping = 0;

    public function __construct()
    {
        Http::fake(fn (Request $request): ?PromiseInterface => $this->handle($request));
    }

    /** @param  array<string, string>  $entries  path in the zip => contents ('' with a trailing slash: a folder) */
    public static function zip(array $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'world');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            if (str_ends_with((string) $name, '/')) {
                $zip->addEmptyDir(mb_rtrim((string) $name, '/'));
            } else {
                $zip->addFromString((string) $name, $contents);
            }
        }

        $zip->close();
        $data = (string) file_get_contents($path);
        @unlink($path);

        return $data;
    }

    /**
     * The entry names of a zip held in the fake filesystem.
     *
     * @return list<string>
     */
    public function zipNames(string $path): array
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'world');
        file_put_contents($file, $this->files[$path] ?? '');
        $zip = new ZipArchive;
        $zip->open($file);

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }

        $zip->close();
        @unlink($file);
        sort($names);

        return $names;
    }

    public function file(string $path, string $contents): self
    {
        $path = $this->clean($path);
        $this->ensureParents($path);
        $this->files[$path] = $contents;

        return $this;
    }

    public function directory(string $path): self
    {
        $this->ensureParents($this->clean($path).'/x');

        return $this;
    }

    /** @return list<array{method: string, url: string, data: array<mixed>}> */
    public function requestsTo(string $pattern): array
    {
        return array_values(array_filter($this->requests, fn (array $request): bool => Str::is($pattern, $request['url'])));
    }

    private function handle(Request $request): ?PromiseInterface
    {
        $data = $request->isJson() ? ($request->data() ?: []) : [];
        $this->requests[] = ['method' => $request->method(), 'url' => $request->url(), 'data' => $data];

        if (str_contains($request->url(), '/download/file')) {
            return $this->download($request);
        }

        if (preg_match('#/api/servers/[^/?]+/(.+?)(\?|$)#', $request->url(), $match) === 1) {
            return $this->wings($request, $match[1], $data);
        }

        if (preg_match('#/api/servers/[^/?]+$#', $request->url()) === 1) {
            if ($this->state === 'stopping' && ++$this->stopping >= $this->stopTakes) {
                $this->state = 'offline';
            }

            return Http::response(['state' => $this->state, 'is_suspended' => false, 'utilization' => []]);
        }

        return null;
    }

    private function download(Request $request): PromiseInterface
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $parts = explode('.', (string) ($query['token'] ?? ''));
        $claims = json_decode(base64_decode(strtr($parts[1] ?? '', '-_', '+/')), true);
        $path = $this->clean(is_array($claims) ? (string) ($claims['file_path'] ?? '') : '');
        $this->downloads[] = ['headers' => $request->headers(), 'path' => $path];

        if (! isset($this->files[$path])) {
            return Http::response(['error' => 'not found'], 404);
        }

        $body = $this->files[$path];
        $range = $request->header('Range')[0] ?? null;
        if ($this->honourRange && is_string($range) && preg_match('/^bytes=-(\d+)$/', $range, $match) === 1) {
            $size = mb_strlen($body, '8bit');
            $length = min((int) $match[1], $size);

            return Http::response(mb_substr($body, $size - $length, null, '8bit'), 206, ['Content-Range' => sprintf('bytes %d-%d/%d', $size - $length, $size - 1, $size)]);
        }

        return Http::response($body, 200);
    }

    /** @param  array<mixed>  $data */
    private function wings(Request $request, string $action, array $data): PromiseInterface
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        switch ($action) {
            case 'files/list-directory':
                $directory = $this->clean((string) ($query['directory'] ?? '/'));

                return isset($this->directories[$directory])
                    ? Http::response($this->listing($directory))
                    : Http::response(['error' => 'not found'], 404);
            case 'files/contents':
                $file = $this->clean((string) ($query['file'] ?? ''));

                return isset($this->files[$file])
                    ? Http::response($this->files[$file], 200, ['Content-Length' => (string) mb_strlen($this->files[$file], '8bit')])
                    : Http::response(['error' => 'not found'], 404);
            case 'files/write':
                $this->file((string) ($query['file'] ?? ''), $request->body());

                return Http::response('', 204);
            case 'files/create-directory':
                $parent = $this->clean((string) $data['path']);
                if (! isset($this->directories[$parent])) {
                    return Http::response(['error' => 'no parent'], 400);
                }

                $this->directories[$this->join($parent, (string) $data['name'])] = true;

                return Http::response('', 204);
            case 'files/delete':
                foreach ((array) $data['files'] as $file) {
                    $path = $this->join((string) $data['root'], (string) $file);
                    if (! isset($this->files[$path]) && ! isset($this->directories[$path])) {
                        return Http::response(['error' => 'not found'], 404);
                    }

                    $this->delete($path);
                }

                return Http::response('', 204);
            case 'files/rename':
                foreach ((array) $data['files'] as $rename) {
                    $from = $this->join((string) $data['root'], (string) $rename['from']);
                    $to = $this->join((string) $data['root'], (string) $rename['to']);
                    $parent = Str::contains($to, '/') ? Str::beforeLast($to, '/') : '';
                    if (isset($this->files[$to]) || isset($this->directories[$to]) || ! isset($this->directories[$parent])) {
                        return Http::response(['error' => 'cannot rename to '.$to], 400);
                    }

                    if (! $this->move($from, $to)) {
                        return Http::response(['error' => 'missing '.$from], 404);
                    }
                }

                return Http::response('', 204);
            case 'files/compress':
                $root = $this->clean((string) $data['root']);
                $entries = [];
                foreach ((array) $data['files'] as $file) {
                    $base = $this->join($root, (string) $file);
                    foreach ($this->files as $path => $contents) {
                        if ($path === $base || str_starts_with($path, $base.'/')) {
                            $entries[mb_substr($path, $root === '' ? 0 : mb_strlen($root) + 1)] = $contents;
                        }
                    }
                }

                $name = (string) ($data['name'] ?? 'archive.tar.gz');
                $this->file($this->join($root, $name), self::zip($entries));

                return Http::response($this->entry(basename($name), true, 1));
            case 'files/decompress':
                $root = $this->clean((string) $data['root']);
                $archive = $this->join($root, (string) $data['file']);
                $path = (string) tempnam(sys_get_temp_dir(), 'unzip');
                file_put_contents($path, $this->files[$archive] ?? '');
                $zip = new ZipArchive;
                if ($zip->open($path) !== true) {
                    return Http::response(['error' => 'not an archive'], 400);
                }

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (str_ends_with($name, '/')) {
                        $this->directory($this->join($root, $name));

                        continue;
                    }

                    $this->file($this->join($root, $name), (string) $zip->getFromIndex($i));
                }

                $zip->close();
                @unlink($path);

                return Http::response('', 204);
            case 'commands':
                if ($this->state !== 'running') {
                    return Http::response(['error' => 'server is not running'], 502);
                }

                $this->commands = [...$this->commands, ...(array) $data['commands']];

                return Http::response('', 204);
            case 'power':
                $this->power[] = (string) $data['action'];
                $this->state = match ((string) $data['action']) {
                    'stop' => 'stopping',
                    'start' => 'running',
                    default => $this->state,
                };
                $this->stopping = 0;

                return Http::response('', 204);
            case 'backup':
                return Http::response('', 204);
        }

        return Http::response(['error' => 'unexpected '.$action], 500);
    }

    private function move(string $from, string $to): bool
    {
        if (isset($this->files[$from])) {
            $this->files[$to] = $this->files[$from];
            unset($this->files[$from]);

            return true;
        }

        if (! isset($this->directories[$from])) {
            return false;
        }

        foreach (array_keys($this->directories) as $directory) {
            if ($directory === $from || str_starts_with($directory, $from.'/')) {
                unset($this->directories[$directory]);
                $this->directories[$to.mb_substr($directory, mb_strlen($from))] = true;
            }
        }

        foreach ($this->files as $path => $contents) {
            if (str_starts_with($path, $from.'/')) {
                unset($this->files[$path]);
                $this->files[$to.mb_substr($path, mb_strlen($from))] = $contents;
            }
        }

        return true;
    }

    /** @return list<array<string, mixed>> */
    private function listing(string $directory): array
    {
        $entries = [];
        $prefix = $directory === '' ? '' : $directory.'/';
        foreach (array_keys($this->directories) as $path) {
            if ($path !== '' && $path !== $directory && str_starts_with($path, $prefix) && ! str_contains(mb_substr($path, mb_strlen($prefix)), '/')) {
                $entries[] = $this->entry(mb_substr($path, mb_strlen($prefix)), false, 0, $path);
            }
        }

        foreach ($this->files as $path => $contents) {
            if (str_starts_with($path, $prefix) && ! str_contains(mb_substr($path, mb_strlen($prefix)), '/')) {
                $entries[] = $this->entry(mb_substr($path, mb_strlen($prefix)), true, mb_strlen($contents, '8bit'), $path);
            }
        }

        return $entries;
    }

    /** @return array<string, mixed> */
    private function entry(string $name, bool $file, int $size, string $path = ''): array
    {
        $modified = $this->modified[$path] ?? now()->toIso8601String();

        return ['name' => $name, 'mode' => '-rw-r--r--', 'mode_bits' => '0644', 'size' => $size, 'file' => $file, 'symlink' => false, 'mime' => $file ? 'application/octet-stream' : 'inode/directory', 'created' => $modified, 'modified' => $modified];
    }

    private function delete(string $path): void
    {
        unset($this->files[$path], $this->directories[$path]);
        foreach (array_keys($this->files) as $file) {
            if (str_starts_with($file, $path.'/')) {
                unset($this->files[$file]);
            }
        }

        foreach (array_keys($this->directories) as $directory) {
            if (str_starts_with($directory, $path.'/')) {
                unset($this->directories[$directory]);
            }
        }
    }

    private function ensureParents(string $path): void
    {
        $parts = explode('/', $path);
        array_pop($parts);
        $current = '';
        foreach ($parts as $part) {
            $current = $current === '' ? $part : $current.'/'.$part;
            $this->directories[$current] = true;
        }
    }

    private function join(string $root, string $name): string
    {
        return $this->clean($this->clean($root).'/'.$name);
    }

    private function clean(string $path): string
    {
        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }
}
