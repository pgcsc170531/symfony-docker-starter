<?php

namespace App\Help;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared machinery for the in-app help centre.
 *
 * Edus has three firewalls (tenant/parent, landlord and agent), so each area
 * gets its own thin controller under its own prefix (`/help`, `/admin/help`,
 * `/agent/help`) and declares its scope and route names below. The behaviour is
 * identical everywhere: the "?" icon passes `from` (the screen to return to)
 * and `route` (the Symfony route name, so the right guide opens).
 */
abstract class AbstractHelpController extends AbstractController
{
    public function __construct(
        protected readonly Manual $manual,
        protected readonly MarkdownLite $markdown,
    ) {
    }

    /** tenant | landlord | agent */
    abstract protected function scope(): string;

    /** Route name of the Help Centre landing page for this area. */
    abstract protected function indexRoute(): string;

    /** Route name of a guide page for this area. */
    abstract protected function pageRoute(): string;

    /** Where "Back to the app" goes when `?from=` is missing. */
    abstract protected function defaultBack(): string;

    protected function helpIndex(Request $request): Response
    {
        $from = $this->returnTo($request);
        $q = trim((string) $request->query->get('q', ''));

        // The "?" icon passes the screen being viewed: land on its guide rather
        // than the Help Centre contents when one exists.
        if ($q === '' && $from !== '') {
            $slug = $this->manual->slugForRoute((string) $request->query->get('route', ''), $this->scope());

            if ($slug !== $this->manual->homeSlug()) {
                return $this->redirect($this->helpUrl($slug, $from));
            }
        }

        $html = '';

        if ($q === '') {
            $home = $this->manual->homePage();

            if ($home !== null) {
                $html = $this->renderMarkdown($this->manual->read((string) $home['file']), $from);
            }
        }

        return $this->renderHelp('help/index.html.twig', null, [
            'html' => $html,
            'q' => $q,
            'hits' => $q === '' ? [] : $this->manual->search($q, $this->scope()),
            'from' => $from,
        ]);
    }

    protected function helpPage(Request $request, string $slug): Response
    {
        $from = $this->returnTo($request);
        $page = $this->manual->page($slug);

        if ($page === null) {
            // Unknown guide: the icon must still land somewhere useful.
            return $this->redirect($this->helpUrl('', $from));
        }

        if (!$this->manual->can($page, $this->scope())) {
            return $this->renderHelp('help/page.html.twig', null, [
                'html' => '',
                'q' => '',
                'hits' => [],
                'from' => $from,
                'notAllowed' => true,
            ], 403);
        }

        $html = $this->renderMarkdown($this->manual->read((string) $page['file']), $from);

        return $this->renderHelp('help/page.html.twig', $page, [
            'html' => $html,
            'q' => '',
            'hits' => [],
            'from' => $from,
        ]);
    }

    /**
     * @param array<string,mixed>|null $page
     * @param array{html: string, q: string, hits: array<int,array<string,string>>, from: string, notAllowed?: bool} $extra
     */
    private function renderHelp(string $template, ?array $page, array $extra, int $status = 200): Response
    {
        $notAllowed = !empty($extra['notAllowed']);
        $title = $page !== null
            ? (string) $page['title']
            : ($notAllowed ? 'Not available for your role' : 'Help Centre');

        $response = $this->render($template, [
            'page' => $page,
            'html' => $extra['html'],
            'q' => $extra['q'],
            'hits' => $extra['hits'],
            'manual_nav' => $this->manual->nav($this->scope()),
            'from' => $extra['from'],
            'back' => $extra['from'] !== '' ? $extra['from'] : $this->defaultBack(),
            'manual_title' => $title,
            'not_allowed' => $notAllowed,
            'help_index_route' => $this->indexRoute(),
            'help_page_route' => $this->pageRoute(),
        ]);

        if ($status !== 200) {
            $response->setStatusCode($status);
        }

        return $response;
    }

    /** Markdown → HTML, with manual cross-links routed and `from` kept. */
    private function renderMarkdown(string $raw, string $from): string
    {
        [, $body] = MarkdownLite::splitFrontMatter($raw);

        $html = $this->markdown->toHtml($body);

        // A relative `help/foo` link written in Markdown would resolve against
        // the current path; point it at this area's guide route instead.
        $prefix = rtrim($this->generateUrl($this->indexRoute()), '/');
        $html = str_replace('href="help/', 'href="' . $prefix . '/', $html);

        if ($from !== '') {
            $html = (string) preg_replace_callback(
                '~href="' . preg_quote($prefix, '~') . '/([a-z0-9\-]+)"~i',
                static fn (array $m): string => 'href="' . $prefix . '/' . $m[1] . '?from=' . rawurlencode($from),
                $html
            );
        }

        return $html;
    }

    private function helpUrl(string $slug, string $from): string
    {
        $url = $slug === ''
            ? $this->generateUrl($this->indexRoute())
            : $this->generateUrl($this->pageRoute(), ['slug' => $slug]);

        return $from === '' ? $url : $url . '?from=' . rawurlencode($from);
    }

    /**
     * Where "Back to the app" points: `?from=`, the screen the "?" icon passed.
     *
     * Only the path is kept, and never a help path — the button must leave the
     * manual. Same open-redirect guard as Salepoint's help centre.
     */
    private function returnTo(Request $request): string
    {
        $from = trim((string) $request->query->get('from', ''));

        if ($from === '') {
            return '';
        }

        $path = parse_url($from, PHP_URL_PATH);

        if (!\is_string($path) || $path === ''
            || str_starts_with($path, '/help')
            || str_starts_with($path, '/admin/help')
            || str_starts_with($path, '/agent/help')) {
            return '';
        }

        $host = parse_url($from, PHP_URL_HOST);

        if (\is_string($host) && $host !== '' && strcasecmp($host, $request->getHost()) !== 0) {
            return '';
        }

        return $path;
    }
}
