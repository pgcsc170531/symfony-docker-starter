<?php

namespace App\Help;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The in-app help manual: an index of Markdown guides on disk, and the rules
 * deciding who may read each one.
 *
 * Modelled on Salepoint's help centre. Content is plain Markdown under
 * `docs/manual/help/` — one file per screen (`screens/`) and per job
 * (`playbooks/`), with flat front matter:
 *
 *   title:   the heading shown in the manual
 *   route:   Symfony route name(s), comma separated — matched on the full name
 *            first, then the longest prefix, so `app_tenant_report_student`
 *            reaches the report-card guide while `app_tenant_report_fees` reaches
 *            fee reporting. This is what makes the header "?" land on the guide
 *            for the screen you are on.
 *   roles:   comma separated roles that may open the page (ROLE_BURSAR…).
 *            Evaluated through Symfony's AuthorizationChecker, so role
 *            inheritance (ROLE_ADMIN ⊃ ROLE_BURSAR) works. Empty = any signed-in
 *            user.
 *   scope:   tenant | landlord | agent — which part of the app this page belongs
 *            to. Empty = shown everywhere (home page, shared guides).
 *   hidden:  1 keeps a page reachable by the "?" icon but out of the contents
 *            rail.
 *   summary: one line shown under the title.
 *
 * There is no database on purpose: the Help icon must keep working even when a
 * migration is behind, and a guide can be edited and deployed like the rest of
 * the documentation.
 */
final class Manual
{
    /** Directory => kind. Order matters: home first, then the groups. */
    private const KINDS = ['' => 'home', 'screens' => 'screen', 'playbooks' => 'playbook'];

    /** @var array<string,array<string,mixed>>|null */
    private ?array $pages = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        private readonly AuthorizationCheckerInterface $auth,
    ) {
    }

    public function root(): string
    {
        $dir = $this->projectDir . '/docs/manual/help';

        return is_dir($dir) ? rtrim($dir, '/') . '/' : '';
    }

    /**
     * Every page, keyed by slug.
     *
     * @return array<string,array<string,mixed>>
     */
    public function all(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }

        return $this->pages = $this->readFolder($this->root());
    }

    public function homeSlug(): string
    {
        foreach ($this->all() as $slug => $page) {
            if (($page['kind'] ?? '') === 'home') {
                return $slug;
            }
        }

        return 'index';
    }

    /** @return array<string,mixed>|null */
    public function homePage(): ?array
    {
        return $this->all()[$this->homeSlug()] ?? null;
    }

    /** @return array<string,mixed>|null */
    public function page(string $slug): ?array
    {
        return $this->all()[$slug] ?? null;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function readFolder(string $base): array
    {
        $pages = [];

        if ($base === '') {
            return $pages;
        }

        foreach (self::KINDS as $dir => $kind) {
            $path = $dir === '' ? $base : $base . $dir . '/';
            $files = is_dir($path) ? glob($path . '*.md') : false;

            if ($files === false || $files === []) {
                continue;
            }

            sort($files);

            foreach ($files as $file) {
                $name = basename($file, '.md');

                // `_template.md` (and anything starting with _) is scaffolding.
                if (str_starts_with($name, '_')) {
                    continue;
                }

                $meta = $this->metaOf($file);
                $slug = ($meta['slug'] ?? '') !== '' ? $meta['slug'] : $name;

                $pages[$slug] = array_merge([
                    'title' => ucwords(str_replace('-', ' ', $name)),
                    'route' => '',
                    'roles' => '',
                    'scope' => '',
                    'summary' => '',
                    'hidden' => '',
                ], $meta);

                $pages[$slug]['slug'] = $slug;
                $pages[$slug]['kind'] = $kind;
                $pages[$slug]['file'] = $file;
            }
        }

        return $pages;
    }

    /** @return array<string,string> */
    private function metaOf(string $path): array
    {
        $meta = [];
        $handle = @fopen($path, 'r');

        if ($handle === false) {
            return $meta;
        }

        $first = fgets($handle);

        if ($first === false || rtrim($first) !== '---') {
            fclose($handle);

            return $meta;
        }

        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line);

            if ($line === '---') {
                break;
            }

            if (!str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);
            $meta[trim($key)] = trim($value);
        }

        fclose($handle);

        return $meta;
    }

    public function read(string $file): string
    {
        $raw = @file_get_contents($file);

        return $raw === false ? '' : $raw;
    }

    /**
     * May this user open the page in this part of the app?
     *
     * @param array<string,mixed> $page
     */
    public function can(array $page, string $scope): bool
    {
        $pageScope = trim((string) ($page['scope'] ?? ''));

        if ($pageScope !== '' && $pageScope !== $scope) {
            return false;
        }

        $roles = trim((string) ($page['roles'] ?? ''));

        if ($roles === '') {
            return true;
        }

        foreach (explode(',', $roles) as $role) {
            $role = trim($role);

            if ($role !== '' && $this->auth->isGranted($role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The pages this user may open, grouped for the contents rail.
     *
     * @return array{screen: array<string,array<string,mixed>>, playbook: array<string,array<string,mixed>>}
     */
    public function nav(string $scope): array
    {
        $out = ['screen' => [], 'playbook' => []];

        foreach ($this->all() as $slug => $page) {
            $kind = (string) ($page['kind'] ?? '');

            if (!isset($out[$kind])) {
                continue;
            }

            if (!empty($page['hidden']) && (string) $page['hidden'] !== '0') {
                continue;
            }

            if (!$this->can($page, $scope)) {
                continue;
            }

            $out[$kind][$slug] = $page;
        }

        uasort($out['screen'], static fn (array $a, array $b): int => strcasecmp((string) $a['title'], (string) $b['title']));
        uasort($out['playbook'], static fn (array $a, array $b): int => strcasecmp((string) $a['title'], (string) $b['title']));

        return $out;
    }

    /**
     * Which guide documents this route?
     *
     * Exact route-name match first; then the longest declared prefix. Falls back
     * to the home page so the Help icon is never a dead link.
     */
    public function slugForRoute(?string $route, string $scope): string
    {
        $route = trim((string) $route);

        if ($route === ''
            || str_starts_with($route, 'app_help')
            || str_starts_with($route, 'landlord_help')
            || str_starts_with($route, 'agent_help')) {
            return $this->homeSlug();
        }

        $best = null;
        $bestLength = -1;

        foreach ($this->all() as $slug => $page) {
            if (!$this->can($page, $scope)) {
                continue;
            }

            foreach (explode(',', (string) ($page['route'] ?? '')) as $entry) {
                $entry = trim($entry);

                if ($entry === '') {
                    continue;
                }

                if ($entry === $route) {
                    return $slug;
                }

                if (str_starts_with($route, $entry) && strlen($entry) > $bestLength) {
                    $best = $slug;
                    $bestLength = strlen($entry);
                }
            }
        }

        return $best ?? $this->homeSlug();
    }

    /**
     * Substring search over titles, summaries and bodies — the manual is small
     * enough that no index is needed.
     *
     * @return array<int,array{slug:string,title:string,kind:string,excerpt:string}>
     */
    public function search(string $q, string $scope): array
    {
        $needle = $this->lower(trim($q));
        $hits = [];

        if ($needle === '') {
            return $hits;
        }

        foreach ($this->nav($scope) as $kind => $pages) {
            foreach ($pages as $slug => $page) {
                $raw = $this->read((string) $page['file']);

                if ($raw === '') {
                    continue;
                }

                [, $body] = MarkdownLite::splitFrontMatter($raw);
                $haystack = $this->lower((string) $page['title'] . ' ' . (string) $page['summary'] . ' ' . $body);
                $pos = strpos($haystack, $needle);

                if ($pos === false) {
                    continue;
                }

                $start = max(0, $pos - 60);
                $excerpt = trim((string) preg_replace('/\s+/', ' ', $this->slice($haystack, $start, 160)));

                $hits[] = [
                    'slug' => $slug,
                    'title' => (string) $page['title'],
                    'kind' => $kind,
                    'excerpt' => ($start > 0 ? '… ' : '') . $excerpt . ' …',
                ];
            }
        }

        return $hits;
    }

    /**
     * The runtime image does not install mbstring (composer.json asks for
     * ctype + iconv only), so the multibyte helpers are used when present and
     * plain string functions otherwise. Search is best-effort, not linguistic.
     */
    private function lower(string $value): string
    {
        return \function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }

    private function slice(string $value, int $start, int $length): string
    {
        if (\function_exists('mb_substr')) {
            return mb_substr($value, $start, $length);
        }

        $slice = substr($value, $start, $length);

        // Drop a trailing broken UTF-8 sequence so the excerpt stays valid text.
        return \function_exists('iconv') ? (string) @iconv('UTF-8', 'UTF-8//IGNORE', $slice) : $slice;
    }
}
