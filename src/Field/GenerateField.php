<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  System.dc_jsitemap
 *
 * @copyright   Copyright (C) Design Cart. All rights reserved.
 * @license     GNU General Public License version 3 or later
 */

namespace Joomla\Plugin\System\DcJsitemap\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

/**
 * Button that opens the frontend sitemap generator on the real site root.
 *
 * @since  1.1.2
 */
class GenerateField extends FormField
{
    /**
     * @var string
     */
    protected $type = 'Generate';

    protected function getInput(): string
    {
        $url = htmlspecialchars($this->getGenerateUrl(), ENT_QUOTES, 'UTF-8');

        return '<a href="' . $url . '" target="_blank" rel="noopener" class="btn btn-primary">'
            . Text::_('PLG_SYSTEM_DCSITEMAP_GENERATE_NOW_BUTTON')
            . '</a>'
            . '<div class="form-text mt-2">' . Text::_('PLG_SYSTEM_DCSITEMAP_GENERATE_NOW_HINT') . '</div>';
    }

    /**
     * Frontend URL of this installation, without the administrator path.
     */
    private function getGenerateUrl(): string
    {
        $root = preg_replace('#/administrator/?$#', '/', Uri::root()) ?? Uri::root();

        return rtrim($root, '/') . '/?dc_jsitemap=1';
    }
}
