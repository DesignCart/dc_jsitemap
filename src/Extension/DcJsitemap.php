<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.dc_jsitemap
 *
 * @copyright   Copyright (C) Design Cart. All rights reserved.
 * @license     GNU General Public License version 3 or later
 */

namespace Joomla\Plugin\System\DcJsitemap\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Event\Application\AfterRouteEvent;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;
use Joomla\Filesystem\File;

/**
 * Generates sitemap.xml from articles, categories and menu items.
 *
 * @since  1.1.0
 */
final class DcJsitemap extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    protected $autoloadLanguage = true;

    /**
     * @var array<int, int>|null
     */
    private ?array $articleMenu = null;

    /**
     * @var array<int, int>|null
     */
    private ?array $categoryMenu = null;

    /**
     * @var array<int, int>
     */
    private array $categoryParents = [];

    public static function getSubscribedEvents(): array
    {
        return [
            'onAfterRoute' => 'onAfterRoute',
        ];
    }

    public function onAfterRoute(AfterRouteEvent $event): void
    {
        $app = $event->getApplication();

        if (!$app->isClient('site')) {
            return;
        }

        if ($app->getInput()->getInt('dc_jsitemap', 0) === 1) {
            $this->generateSitemap();
            echo 'Sitemap wygenerowana ręcznie.';
            $app->close();
        }

        $this->autoGenerateSitemap();
    }

    private function autoGenerateSitemap(): void
    {
        $path = JPATH_ROOT . '/sitemap.xml';

        if (!is_file($path)) {
            $this->generateSitemap();

            return;
        }

        if ((time() - filemtime($path)) > 86400) {
            $this->generateSitemap();
        }
    }

    private function generateSitemap(): bool
    {
        $items = [];

        if ($this->params->get('include_articles', 1)) {
            $this->collectArticles($items);
        }

        if ($this->params->get('include_categories', 1)) {
            $this->collectCategories($items);
        }

        if ($this->params->get('include_menu', 1)) {
            $this->collectMenuItems($items);
        }

        $xml  = $this->buildXML(array_values($items));
        $path = JPATH_ROOT . '/sitemap.xml';

        try {
            File::write($path, $xml);
        } catch (\Exception $e) {
            Log::add('DC Sitemap: Write error: ' . $e->getMessage(), Log::ERROR, 'dc_jsitemap');

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, array{loc: string, lastmod: string, priority: string}>  $items
     */
    private function collectArticles(array &$items): void
    {
        $db  = $this->getDatabase();
        $now = date('Y-m-d H:i:s');
        $nullDate = $db->getNullDate();

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('id'),
                $db->quoteName('alias'),
                $db->quoteName('catid'),
                $db->quoteName('modified'),
                $db->quoteName('language'),
            ])
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('state') . ' = 1')
            ->where($db->quoteName('access') . ' = 1')
            ->where('(' . $db->quoteName('publish_up') . ' IS NULL OR ' . $db->quoteName('publish_up') . ' <= ' . $db->quote($now) . ')')
            ->where('(' . $db->quoteName('publish_down') . ' IS NULL OR ' . $db->quoteName('publish_down') . ' = ' . $db->quote($nullDate) . ' OR ' . $db->quoteName('publish_down') . ' >= ' . $db->quote($now) . ')');

        $db->setQuery($query);
        $rows     = $db->loadObjectList() ?: [];
        $priority = (string) $this->params->get('priority_articles', '0.6');
        $language = $this->getApplication()->getLanguage()->getTag();

        foreach ($rows as $row) {
            if (!$this->languageMatches((string) $row->language, $language)) {
                continue;
            }

            $itemId = $this->findArticleItemid((int) $row->id, (int) $row->catid);

            if ($itemId === null) {
                continue;
            }

            $link = 'index.php?option=com_content&view=article&id=' . (int) $row->id . ':' . $row->alias
                . '&catid=' . (int) $row->catid
                . '&Itemid=' . $itemId;

            $loc = $this->toLoc($link);

            if ($loc === null) {
                continue;
            }

            $this->addItem(
                $items,
                $loc,
                $row->modified ? substr((string) $row->modified, 0, 10) : date('Y-m-d'),
                $priority
            );
        }
    }

    /**
     * @param  array<string, array{loc: string, lastmod: string, priority: string}>  $items
     */
    private function collectCategories(array &$items): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('id'),
                $db->quoteName('language'),
            ])
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('access') . ' = 1')
            ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('id') . ' > 1');

        $db->setQuery($query);
        $rows     = $db->loadObjectList() ?: [];
        $priority = (string) $this->params->get('priority_categories', '0.5');
        $language = $this->getApplication()->getLanguage()->getTag();

        foreach ($rows as $row) {
            if (!$this->languageMatches((string) $row->language, $language)) {
                continue;
            }

            $itemId = $this->findCategoryItemid((int) $row->id);

            if ($itemId === null) {
                continue;
            }

            $link = 'index.php?option=com_content&view=category&id=' . (int) $row->id . '&Itemid=' . $itemId;
            $loc  = $this->toLoc($link);

            if ($loc === null) {
                continue;
            }

            $this->addItem($items, $loc, date('Y-m-d'), $priority);
        }
    }

    /**
     * @param  array<string, array{loc: string, lastmod: string, priority: string}>  $items
     */
    private function collectMenuItems(array &$items): void
    {
        $menu     = $this->getApplication()->getMenu();
        $priority = (string) $this->params->get('priority_menu', '0.8');
        $language = $this->getApplication()->getLanguage()->getTag();

        foreach ($menu->getMenu() as $item) {
            if (
                empty($item->link)
                || (int) $item->access !== 1
                || \in_array($item->type, ['separator', 'heading', 'alias', 'url'], true)
                || !$this->languageMatches((string) ($item->language ?? '*'), $language)
            ) {
                continue;
            }

            $link = $item->link . (str_contains($item->link, '?') ? '&' : '?') . 'Itemid=' . (int) $item->id;
            $loc  = $this->toLoc($link, true);

            if ($loc === null) {
                continue;
            }

            $this->addItem($items, $loc, date('Y-m-d'), $priority);
        }
    }

    private function findArticleItemid(int $id, int $catid): ?int
    {
        $this->indexContentMenu();

        if (isset($this->articleMenu[$id])) {
            return $this->articleMenu[$id];
        }

        return $this->findCategoryItemid($catid);
    }

    private function findCategoryItemid(int $catid): ?int
    {
        $this->indexContentMenu();
        $this->loadCategoryParents();

        $current = $catid;
        $guard   = 0;

        while ($current > 1 && $guard < 20) {
            if (isset($this->categoryMenu[$current])) {
                return $this->categoryMenu[$current];
            }

            $current = $this->categoryParents[$current] ?? 0;
            $guard++;
        }

        return null;
    }

    private function indexContentMenu(): void
    {
        if ($this->articleMenu !== null) {
            return;
        }

        $this->articleMenu  = [];
        $this->categoryMenu = [];
        $items              = $this->getApplication()->getMenu()->getItems('component', 'com_content') ?: [];

        foreach ($items as $item) {
            if ((int) $item->access !== 1) {
                continue;
            }

            $view = $item->query['view'] ?? '';

            if ($view === 'article' && isset($item->query['id'])) {
                $this->articleMenu[(int) $item->query['id']] = (int) $item->id;
            }

            if ($view === 'category' && isset($item->query['id'])) {
                $id = (int) $item->query['id'];

                if (!isset($this->categoryMenu[$id]) || (($item->query['layout'] ?? '') === 'blog')) {
                    $this->categoryMenu[$id] = (int) $item->id;
                }
            }
        }
    }

    private function loadCategoryParents(): void
    {
        if ($this->categoryParents !== []) {
            return;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('parent_id')])
            ->from($db->quoteName('#__categories'))
            ->where($db->quoteName('extension') . ' = ' . $db->quote('com_content'));

        $db->setQuery($query);

        foreach ($db->loadObjectList() ?: [] as $row) {
            $this->categoryParents[(int) $row->id] = (int) $row->parent_id;
        }
    }

    /**
     * Build an absolute SEF URL.
     *
     * Query-string routes are dropped. Menu items may keep the SEF path when the
     * component router leaves its own view vars behind (string keys such as page=).
     */
    private function toLoc(string $query, bool $menuItem = false): ?string
    {
        $url = Route::_($query, false, Route::TLS_IGNORE, true);

        if (!\is_string($url) || $url === '') {
            return null;
        }

        $parts = parse_url($url);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $path     = $parts['path'] ?? '/';
        $basePath = rtrim(Uri::root(true), '/');
        $isHome   = rtrim($path, '/') === $basePath;

        if (!empty($parts['query']) && (!$menuItem || $isHome)) {
            return null;
        }

        if (str_contains($path, 'index.php')) {
            return null;
        }

        if ($isHome) {
            $path = ($basePath === '' ? '/' : $basePath . '/');
        } elseif ($this->getApplication()->get('sef_suffix') && !preg_match('/\.[a-z0-9]{1,5}$/i', $path)) {
            $path = rtrim($path, '/') . '.html';
        }

        $loc = $parts['scheme'] . '://' . $parts['host'];

        if (!empty($parts['port'])) {
            $loc .= ':' . $parts['port'];
        }

        return $loc . $path;
    }

    private function languageMatches(string $itemLanguage, string $current): bool
    {
        return $itemLanguage === '' || $itemLanguage === '*' || $itemLanguage === $current;
    }

    /**
     * @param  array<string, array{loc: string, lastmod: string, priority: string}>  $items
     */
    private function addItem(array &$items, string $loc, string $lastmod, string $priority): void
    {
        $key = $this->normalizeLoc($loc);

        if (isset($items[$key])) {
            if ((float) $priority > (float) $items[$key]['priority']) {
                $items[$key]['priority'] = $priority;
            }

            return;
        }

        $items[$key] = [
            'loc'      => $loc,
            'lastmod'  => $lastmod,
            'priority' => $priority,
        ];
    }

    private function normalizeLoc(string $loc): string
    {
        $parts = parse_url($loc);
        $path  = $parts['path'] ?? '/';

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return strtolower(($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '') . $port) . $path;
    }

    private function buildXML(array $items): string
    {
        $xml   = [];
        $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
        $xml[] = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach ($items as $i) {
            $xml[] = '  <url>';
            $xml[] = '    <loc>' . htmlspecialchars($i['loc'], ENT_XML1) . '</loc>';
            $xml[] = '    <lastmod>' . $i['lastmod'] . '</lastmod>';
            $xml[] = '    <priority>' . $i['priority'] . '</priority>';
            $xml[] = '  </url>';
        }

        $xml[] = '</urlset>';

        return implode("\n", $xml);
    }
}
