<?php

/**
 * DokuWiki Plugin admidioplugins (Syntax Component: "Add new release" button)
 *
 *   {{admidioplugins>addreleasebutton}}
 *   {{admidioplugins>addreleasebutton en:plugins:someplugin}}
 *
 * Places the "Add new release" button of the release lists where the page wants it, e.g. right
 * below the current release. Without this syntax the button is shown below the first release list
 * of the page; with it, only here (in every place the syntax is used). Like the release list, it
 * adds releases to the page holding the plugin data: this page, its counterpart in the canonical
 * language, or an explicitly named page. Only users who may edit that page see the button.
 *
 * @license GPL-2.0-or-later
 */

use dokuwiki\Extension\SyntaxPlugin;

class syntax_plugin_admidioplugins_addreleasebutton extends SyntaxPlugin
{
    /** @inheritDoc */
    public function getType()
    {
        return 'substition';
    }

    /** @inheritDoc */
    public function getPType()
    {
        return 'block';
    }

    /** @inheritDoc */
    public function getSort()
    {
        return 150;
    }

    /** @inheritDoc */
    public function connectTo($mode)
    {
        $this->Lexer->addSpecialPattern(
            '\{\{admidioplugins>addreleasebutton(?:\s+[^}]*)?\}\}',
            $mode,
            'plugin_admidioplugins_addreleasebutton'
        );
    }

    /** @inheritDoc */
    public function handle($match, $state, $pos, Doku_Handler $handler)
    {
        return ['page' => trim(substr($match, strlen('{{admidioplugins>addreleasebutton'), -2))];
    }

    /** @inheritDoc */
    public function render($format, Doku_Renderer $renderer, $data)
    {
        global $ID;

        if ($format !== 'metadata' && $format !== 'xhtml') {
            return false;
        }

        /** @var helper_plugin_admidioplugins $helper */
        $helper = plugin_load('helper', 'admidioplugins');
        if (!$helper->isReady()) {
            return true;
        }

        $source = $helper->sourcePage((string)$ID, (string)($data['page'] ?? ''));

        if ($format === 'metadata') {
            // Which page the button belongs to depends on struct data (the page cache), and JSINFO
            // tells the browser whether the user may edit that page.
            /** @var Doku_Renderer_metadata $renderer */
            $renderer->meta['plugin']['admidioplugins']['releases'] = true;
            $renderer->meta['plugin']['admidioplugins']['sources'][$source] = true;
            return true;
        }

        /** @var syntax_plugin_admidioplugins_releases $releases */
        $releases = plugin_load('syntax', 'admidioplugins_releases');
        $renderer->doc .= $releases->renderAddButton($helper, $source, $helper->displayLanguage((string)$ID));
        return true;
    }
}
