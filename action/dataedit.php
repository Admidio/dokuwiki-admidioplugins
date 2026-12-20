<?php

/**
 * DokuWiki Plugin admidioplugins (Action Component: plugin data in the editor of translated pages)
 *
 * The admidio_plugin page data lives on the page in the canonical language (en:plugins:x). A page in
 * another language (de:plugins:x) shows that data, and with this component its editor also offers
 * the fields to change it. struct does the actual work: its field editors build the inputs, its
 * validator checks the values, and they are stored on the canonical page with a revision there.
 * This component only points struct at that page, because struct's own editor handles the data of
 * the edited page only.
 *
 * @license GPL-2.0-or-later
 */

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Form\Form;
use dokuwiki\Logger;
use dokuwiki\plugin\struct\meta\AccessDataValidator;
use dokuwiki\plugin\struct\meta\AccessTable;

class action_plugin_admidioplugins_dataedit extends ActionPlugin
{
    /**
     * Name of the posted field array. It is not struct's own (struct_schema_data), so that struct
     * does not take the values for data of the edited page.
     */
    public const VAR = 'admidioplugins_data';

    /**
     * Validated changes that wait for the edited page to be saved.
     *
     * @var array{page: string, validator: AccessDataValidator}|null
     */
    private ?array $pending = null;

    /** @inheritDoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('FORM_EDIT_OUTPUT', 'BEFORE', $this, 'addDataForm');
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'validateData');
        $controller->register_hook('COMMON_WIKIPAGE_SAVE', 'BEFORE', $this, 'saveData');
    }

    /**
     * Add the fields of the plugin data of the canonical page to the editor of a translated page,
     * before the editor's buttons, where struct puts its own fields.
     *
     * Users who may not edit the canonical page, or who find it locked by someone else, get a note
     * that links to it instead.
     *
     * @param Event $event FORM_EDIT_OUTPUT; its data is the editor's form.
     * @param mixed $param Unused.
     */
    public function addDataForm(Event $event, $param): void
    {
        global $ID, $INPUT;

        $source = $this->dataPage((string)$ID);
        if ($source === null) {
            return;
        }

        /** @var helper_plugin_admidioplugins $helper */
        $helper = plugin_load('helper', 'admidioplugins');
        $language = $helper->displayLanguage((string)$ID);
        $link = html_wikilink(':' . $source, $source);
        $note = static fn(string $key, string ...$values): string
            => '<p class="admidioplugins-data-note">' . vsprintf(hsc($helper->langFor($language, $key)), $values) . '</p>';

        $locker = $this->lockedBy($source);
        if (auth_quickaclcheck($source) < AUTH_EDIT) {
            $html = $note('data_readonly', $link);
        } elseif ($locker !== '') {
            $html = $note('data_locked', $link, hsc(editorinfo($locker, true)));
        } else {
            $access = AccessTable::getPageAccess(helper_plugin_admidioplugins::SCHEMA_PLUGIN, $source);
            if (!$access->getSchema()->isEditable()) {
                return;
            }

            /** @var action_plugin_struct_edit $editor */
            $editor = plugin_load('action', 'struct_edit');
            $posted = $INPUT->arr(self::VAR);
            $fields = '';
            foreach ($access->getData() as $field) {
                $label = $field->getColumn()->getLabel();
                if (isset($posted[$label])) {
                    // After a preview or a failed validation, the posted values are shown again.
                    $value = $posted[$label];
                    $field->setValue(is_array($value) ? array_map('cleanText', $value) : cleanText($value), true);
                }
                $fields .= $editor->makeField($field, self::VAR . '[' . $label . ']');
            }

            // data-schema names the cookie in which struct's script remembers a collapsed fieldset.
            $html = '<fieldset data-schema="SRCTadmidioplugins">'
                . '<legend>' . hsc($access->getSchema()->getTranslatedLabel()) . '</legend>'
                . $note('data_note', $link)
                . $fields
                . '</fieldset>';
        }

        /** @var Form $form */
        $form = $event->data;
        // struct's class, so that its script (date pickers, lookups, …) and styles apply.
        $form->addHTML(
            '<div class="struct_entry_form admidioplugins-data">' . $html . '</div>',
            $form->findPositionByAttribute('id', 'wiki__editbar')
        );
    }

    /**
     * Validate the posted plugin data on save and preview, like struct does for the data of the
     * edited page. Invalid data sends a save back to the editor; valid changes are kept until the
     * edited page is saved.
     *
     * @param Event $event ACTION_ACT_PREPROCESS; its data is the action, which may be changed.
     * @param mixed $param Unused.
     */
    public function validateData(Event $event, $param): void
    {
        global $ID, $INPUT;

        $this->pending = null;
        $action = act_clean($event->data);
        if (!in_array($action, ['save', 'preview'], true) || !$INPUT->has(self::VAR)) {
            return;
        }
        $source = $this->dataPage((string)$ID);
        if ($source === null) {
            return;
        }

        $errors = [];
        $locker = $this->lockedBy($source);
        if (auth_quickaclcheck($source) < AUTH_EDIT) {
            $errors[] = sprintf($this->getLang('err_data_acl'), $source);
        } elseif ($locker !== '') {
            $errors[] = sprintf($this->getLang('err_data_locked'), $source, editorinfo($locker, true));
        } else {
            $access = AccessTable::getPageAccess(helper_plugin_admidioplugins::SCHEMA_PLUGIN, $source);
            if (!$access->getSchema()->isEditable()) {
                return;
            }
            $validator = $access->getValidator($INPUT->arr(self::VAR));
            if (!$validator->validate()) {
                $errors = $validator->getErrors();
            } elseif ($action === 'save' && $validator->hasChanges()) {
                $this->pending = ['page' => $source, 'validator' => $validator];
            }
        }

        foreach ($errors as $error) {
            msg(hsc($error), -1);
        }
        if ($errors !== [] && $action === 'save') {
            $event->data = 'edit';
        }
    }

    /**
     * Store the validated plugin data on the canonical page, with a revision there, when the
     * edited page is saved.
     *
     * COMMON_WIKIPAGE_SAVE is triggered after DokuWiki's own checks of the save (security token,
     * spam, edit conflicts) and also when the text of the edited page did not change, so changing
     * only the plugin data works too.
     *
     * @param Event $event COMMON_WIKIPAGE_SAVE; its data describes the page being saved.
     * @param mixed $param Unused.
     */
    public function saveData(Event $event, $param): void
    {
        global $ID;

        if ($this->pending === null || ($event->data['id'] ?? '') !== $ID) {
            return;
        }
        ['page' => $source, 'validator' => $validator] = $this->pending;
        // The revision below saves a page as well and triggers this event again.
        $this->pending = null;

        try {
            /** @var helper_plugin_struct $struct */
            $struct = plugin_load('helper', 'struct');
            $revision = $struct::createPageRevision($source, sprintf($this->getLang('summary_data'), $ID));
            if ($validator->saveData($revision)) {
                return;
            }
            Logger::error('admidioplugins: plugin data of ' . $source . ' not saved from ' . $ID);
        } catch (Throwable $e) {
            Logger::error('admidioplugins: plugin data of ' . $source . ' not saved from ' . $ID, $e->getMessage());
        }
        msg(hsc($this->getLang('err_data_save')), -1);
    }

    /**
     * The page whose plugin data the editor of a page should offer: its counterpart in the
     * canonical language, if that holds plugin data and the page itself does not.
     *
     * @param string $id ID of the edited page.
     * @return string|null The canonical page, or null when the page needs no such fields.
     */
    private function dataPage(string $id): ?string
    {
        if ($id === '' || !plugin_load('action', 'struct_edit')) {
            return null;
        }
        /** @var helper_plugin_admidioplugins $helper */
        $helper = plugin_load('helper', 'admidioplugins');
        if (!$helper->isReady()) {
            return null;
        }
        $source = $helper->sourcePage($id);
        return $source !== $id ? $source : null;
    }

    /**
     * Who else is editing a page at the moment. struct does not offer the data of a locked page
     * either, because saving the page would overwrite it.
     *
     * @param string $page ID of the page holding the plugin data.
     * @return string The user holding the lock of the page, or '' if nobody else does.
     */
    private function lockedBy(string $page): string
    {
        $locker = checklock($page);
        return $locker === false ? '' : (string)$locker;
    }
}
