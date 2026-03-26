<?php

/**
 * @file plugins/generic/editorialAnalytics/controllers/grid/form/AnalyticsSettingsForm.php
 *
 * @brief Settings form for Editorial Analytics plugin.
 */

namespace APP\plugins\generic\editorialAnalytics\controllers\grid\form;

use APP\plugins\generic\editorialAnalytics\EditorialAnalyticsPlugin;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorPost;

class AnalyticsSettingsForm extends Form
{
    private EditorialAnalyticsPlugin $plugin;
    private int $contextId;

    public function __construct(EditorialAnalyticsPlugin $plugin, int $contextId)
    {
        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));
        $this->plugin    = $plugin;
        $this->contextId = $contextId;

        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
    }

    public function initData(): void
    {
        $this->setData('openalexEmail', $this->plugin->getSetting($this->contextId, 'openalexEmail'));
    }

    public function readInputData(): void
    {
        $this->readUserVars(['openalexEmail']);
    }

    public function fetch($request, $template = null, $display = false)
    {
        $templateMgr = \APP\template\TemplateManager::getManager($request);
        $templateMgr->assign([
            'pluginName'    => $this->plugin->getName(),
            'openalexEmail' => $this->getData('openalexEmail'),
        ]);
        return parent::fetch($request, $template, $display);
    }

    public function execute(...$functionArgs)
    {
        $this->plugin->updateSetting($this->contextId, 'openalexEmail', $this->getData('openalexEmail'), 'string');
        parent::execute(...$functionArgs);
    }
}
