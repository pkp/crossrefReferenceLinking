<?php

/**
 * @file CrossrefReferenceLinkingPlugin.inc.php
 *
 * Copyright (c) 2013-2026 Simon Fraser University
 * Copyright (c) 2003-2026 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class CrossrefReferenceLinkingPlugin
 * @brief Reference Linking plugin class
 */

namespace APP\plugins\generic\crossrefReferenceLinking;

use APP\core\Application;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use APP\notification\Notification;
use APP\publication\Publication;
use APP\submission\Submission;
use DOMDocument;
use DOMElement;
use PKP\citation\Citation;
use PKP\citation\CitationDAO;
use PKP\context\Context;
use PKP\core\JSONMessage;
use PKP\db\DAORegistry;
use PKP\doi\Doi;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\plugins\PluginRegistry;

class CrossrefReferenceLinkingPlugin extends GenericPlugin
{
    public const CROSSREF_API_REFS_URL = 'https://doi.crossref.org/getResolvedRefs';

    public const CROSSREF_API_REFS_URL_DEV = 'https://test.crossref.org/getResolvedRefs';

    /**
     * @copydoc Plugin::register()
     */
    public function register($category, $path, $mainContextId = null): bool
    {
        $registered = parent::register($category, $path, $mainContextId);
        if (!$registered) {
            return false;
        }

        if (Application::isUnderMaintenance()) {
            return true;
        }

        // Additional fields added
        Hook::add('Schema::get::submission', [$this, 'addSubmissionSchema']);
        Hook::add('citationdao::getAdditionalFieldNames', [$this, 'getAdditionalCitationFieldNames']);

        // Register scheduled task
        Hook::add('AcronPlugin::parseCronTab', [$this, 'callbackParseCronTab']);

        // Crossref export plugin hooks
        Hook::add('articlecrossrefxmlfilter::execute', [$this, 'addCrossrefCitationsElements']);
        Hook::add('crossrefexportplugin::deposited', [$this, 'getCitationsDiagnosticId']);

        // Citation changed hook
        Hook::add('CitationDAO::afterImportCitations', [$this, 'citationsChanged']);

        // Article page hooks
        Hook::add('Templates::Article::Details::Reference', [$this, 'displayReferenceDOI']);

        return true;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName(): string
    {
        return __('plugins.generic.crossrefReferenceLinking.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription(): string
    {
        return __('plugins.generic.crossrefReferenceLinking.description');
    }

    /**
     * @see Plugin::getActions()
     */
    public function getActions($request, $actionArgs): array
    {
        $actions = parent::getActions($request, $actionArgs);
        if (!$this->getEnabled()) {
            return $actions;
        }
        $router = $request->getRouter();
        $linkAction = new LinkAction(
            id: 'settings',
            actionRequest: new AjaxModal(
                url: $router->url(
                    request: $request,
                    op: 'manage',
                    params: [
                        'verb' => 'settings',
                        'plugin' => $this->getName(),
                        'category' => 'generic'
                    ]
                ),
                title: $this->getDisplayName()
            ),
            title: __('manager.plugins.settings')
        );
        array_unshift($actions, $linkAction);
        return $actions;
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request): JSONMessage
    {
        $context = $request->getContext();
        switch ($request->getUserVar('verb')) {
            case 'settings':
                $form = new CrossrefReferenceLinkingSettingsForm($this, $context->getId());
                $form->initData();
                return new JSONMessage(true, $form->fetch($request));
            case 'save':
                $form = new CrossrefReferenceLinkingSettingsForm($this, $context->getId());
                $form->readInputData();
                if ($form->validate()) {
                    $form->execute($request);
                    $notificationManager = new NotificationManager();
                    $notificationManager->createTrivialNotification(
                        $request->getUser()->getId(),
                        Notification::NOTIFICATION_TYPE_SUCCESS,
                        ['contents' => __('plugins.generic.crossrefReferenceLinking.settings.form.saved')]
                    );
                    return new JSONMessage(true);
                }
                return new JSONMessage(true, $form->fetch($request));
        }
        return parent::manage($args, $request);
    }

    /**
     * Add properties to the submission entity (SchemaDAO-based)
     *
     * @param string $hookName `Schema::get::submission`
     * @param array $args [
     *      @option stdClass $schema
     * ]
     */
    public function addSubmissionSchema(string $hookName, array $args): bool
    {
        $schema = $args[0];

        $schema->properties->{$this->getCitationsDiagnosticIdSettingName()} = (object) [
            'type' => 'string',
            'apiSummary' => true,
            'validation' => ['nullable']
        ];

        $schema->properties->{$this->getAutoCheckSettingName()} = (object) [
            'type' => 'boolean',
            'apiSummary' => true,
            'validation' => ['nullable']
        ];
        return Hook::CONTINUE;
    }

    /**
     * Consider the additional citation setting name 'crossref::doi'.
     */
    public function getAdditionalCitationFieldNames(string $hookName, CitationDAO $citationDao, array &$additionalFields): bool
    {
        $additionalFields[] = $this->getCitationDoiSettingName();
        return Hook::CONTINUE;
    }

    /**
     * @see AcronPlugin::_parseCrontab()
     *
     * @param string $hookName 'AcronPlugin::parseCronTab'
     * @param array $args [
     *  @option array Task files paths
     * ]
     */
    public function callbackParseCronTab(string $hookName, array $args): bool
    {
        if (!$this->getEnabled() ||
            !$this->hasCrossrefCredentials() ||
            !$this->citationsEnabled()) {

                return Hook::CONTINUE;
        }
        /** @var array $taskFilesPath */
        $taskFilesPath =& $args[0]; // Reference needed.
        $taskFilesPath[] = $this->getPluginPath() . '/scheduledTasks.xml';
        return Hook::CONTINUE;
    }

    /**
     * Add references data to the Crossref XML export
     *
     * @param string $hookName 'articlecrossrefxmlfilter::execute'
     * @param array $params [
     *  @option DOMDocument Crossref filter output
     * ]
     */
    public function addCrossrefCitationsElements(string $hookName, array $params): bool
    {
        /** @var DOMDocument $preliminaryOutput */
        $preliminaryOutput =& $params[0];

        $citationDao = DAORegistry::getDAO('CitationDAO'); /** @var CitationDAO $citationDao */

        $rfNamespace = 'http://www.crossref.org/schema/5.3.1';
        $articleNodes = $preliminaryOutput->getElementsByTagName('journal_article');
        foreach ($articleNodes as $articleNode) {
            $doiDataNode = $articleNode->getElementsByTagName('doi_data')->item(0);
            $doiNode = $doiDataNode->getElementsByTagName('doi')->item(0);
            $doiValue = $doiNode->nodeValue;
            // There should be only one DOI
            /** @var Doi $doi */
            $doi = Repo::doi()->getCollector()->filterByIdentifier($doiValue)->getMany()->first();
            if (!$doi) {
                continue;
            }
            $publications = Repo::publication()->getCollector()->filterByDoiIds([$doi->getId()])->getMany();
            if ($publications->count() < 1) {
                continue;
            }
            $submission = Repo::submission()->get($publications->first()->getData('submissionId'));
            if (!$submission) {
                continue;
            }
            // All journal_article nodes exported/deposited in one call belong to the same context,
            // so if the plugin is not enabled/configured here, none of the other nodes will qualify either.
            if (!$this->getEnabled($submission->getData('contextId')) ||
                !$this->hasCrossrefCredentials($submission->getData('contextId')) ||
                !$this->citationsEnabled($submission->getData('contextId'))) {

                    return Hook::CONTINUE;
            }

            $articleCitations = $citationDao->getByPublicationId($submission->getCurrentPublication()->getId());
            $articleCitationsArray = $articleCitations->toArray();
            if (!empty($articleCitationsArray)) {
                $citationListNode = $preliminaryOutput->createElementNS($rfNamespace, 'citation_list');
                foreach ($articleCitationsArray as $citation) {
                    $rawCitation = $citation->getRawCitation();
                    if (!empty($rawCitation)) {
                        $citationNode = $preliminaryOutput->createElementNS($rfNamespace, 'citation');
                        $citationNode->setAttribute('key', $citation->getId());
                        // include the DOI found by Crossref or entered in the reference, if any, and always the unstructured raw citation
                        if ($doi = $citation->getData($this->getCitationDoiSettingName()) ?: $this->extractDoi($rawCitation)) {
                            $node = $preliminaryOutput->createElementNS($rfNamespace, 'doi');
                            $node->appendChild($preliminaryOutput->createTextNode($doi));
                            $citationNode->appendChild($node);
                        }
                        $node = $preliminaryOutput->createElementNS($rfNamespace, 'unstructured_citation');
                        $node->appendChild($preliminaryOutput->createTextNode($rawCitation));
                        $citationNode->appendChild($node);
                        $citationListNode->appendChild($citationNode);
                    }
                }
                $doiDataNode->parentNode->insertBefore($citationListNode, $doiDataNode->nextSibling);
            }
        }
        return Hook::CONTINUE;
    }

    /**
     * During the article DOI registration with Crossref, get the citations diagnostic ID from the Crossref response.
     *
     * @param string $hookName Hook name 'crossrefexportplugin::deposited'
     * @param array $params [
     *  @option CrossrefExportPlugin,
     *  @option string XML response from Crossref deposit,
     *  @option Submission
     * ]
     */
    public function getCitationsDiagnosticId(string $hookName, array $params): bool
    {
        /** @var string $response */
        $response = & $params[1];
        /** @var Submission $submission */
        $submission = & $params[2];

        if (!$submission ||
            !$this->getEnabled($submission->getData('contextId')) ||
            !$this->hasCrossrefCredentials($submission->getData('contextId')) ||
            !$this->citationsEnabled($submission->getData('contextId'))) {

                return Hook::CONTINUE;
        }

        // Get DOMDocument from the response XML string
        $xmlDoc = new DOMDocument();
        $xmlDoc->loadXML($response);
        if ($xmlDoc->getElementsByTagName('citations_diagnostic')->length > 0) {
            $citationsDiagnosticNode = $xmlDoc->getElementsByTagName('citations_diagnostic')->item(0); /** @var DOMElement $citationsDiagnosticNode */
            $citationsDiagnosticCode = $citationsDiagnosticNode->getAttribute('deferred') ;
            //set the citations diagnostic code and the setting for the automatic check
            $submission->setData($this->getCitationsDiagnosticIdSettingName(), $citationsDiagnosticCode);
            $submission->setData($this->getAutoCheckSettingName(), true);
            Repo::submission()->edit($submission, []);
        }
        return Hook::CONTINUE;
    }

    /**
     * Resets the submission data related to Reference Linking Plugin.
     * Used every time the citations for a certain publication are imported.
     *
     * @param string $hookName 'CitationDAO::afterImportCitations'
     * @param array $params [
     *  @option integer The publication ID for which the citations are imported
     * ]
     */
    public function citationsChanged(string $hookName, array $params): bool
    {
        /** @var int $publicationId */
        $publicationId = $params[0];

        $publication = Repo::publication()->get($publicationId);
        if (!$publication) {
            return Hook::CONTINUE;
        }
        $submission = Repo::submission()->get($publication->getData('submissionId'));

        if (!$submission ||
            !$this->getEnabled($submission->getData('contextId')) ||
            !$this->hasCrossrefCredentials($submission->getData('contextId')) ||
            !$this->citationsEnabled($submission->getData('contextId'))) {

                return Hook::CONTINUE;
        }

        if ($submission->getData($this->getCitationsDiagnosticIdSettingName())) {
            $submission->setData($this->getCitationsDiagnosticIdSettingName(), null);
            $submission->setData($this->getAutoCheckSettingName(), null);
            Repo::submission()->edit($submission, []);
        }
        return Hook::CONTINUE;
    }

    /**
     * Insert reference DOI on the citations and article view page.
     *
     * @param string $hookName Hook name 'Templates::Article::Details::Reference'
     * @param array $params [
     *  @option Citation
     *  @option Smarty
     *  @option string Rendered smarty template
     * ]
     */
    public function displayReferenceDOI(string $hookName, array $params): bool
    {
        if (!$this->getEnabled() ||
            !$this->hasCrossrefCredentials() ||
            !$this->citationsEnabled()) {

                return Hook::CONTINUE;
        }

        /** @var Citation $citation */
        $citation = $params[0]['citation'];
        /** @var \Smarty $smarty */
        $smarty = &$params[1];
        /** @var string $output */
        $output = &$params[2];

        $crossrefDoi = $citation->getData($this->getCitationDoiSettingName());
        $rawCitation = (string) $citation->getRawCitation();
        // Display the DOI only if the citation does not already contain it, to avoid duplicate DOIs on the page
        if ($crossrefDoi && !$this->containsDoi($rawCitation, $crossrefDoi)) {
            $crossrefFullUrl = 'https://doi.org/' . $crossrefDoi;
            $smarty->assign('crossrefFullUrl', $crossrefFullUrl);
            $output .= $smarty->fetch($this->getTemplateResource('displayDOI.tpl'));
        }
        return Hook::CONTINUE;
    }

    /**
     * Whether the raw citation contains exactly this DOI, not only a longer one that begins with it
     * (e.g. the DOI of a chapter begins with the DOI of its book).
     */
    public function containsDoi(string $rawCitation, string $doi): bool
    {
        // Only punctuation may follow the DOI. Links can contain the DOI percent-encoded.
        $regex = '/' . preg_quote($doi, '/') . '(?![^\s"<>]*[^\s"<>.,;:)\]\/])/i';
        return (bool) preg_match($regex, rawurldecode($rawCitation));
    }

    /**
     * Extract a DOI, written as doi:10.… or as a doi.org link, from the raw citation.
     *
     * @see https://www.crossref.org/blog/dois-and-matching-regular-expressions/
     */
    public function extractDoi(string $rawCitation): ?string
    {
        // Old DOIs can contain a part like <0130:DNF> or <::AID-CNCR1>. They are matched whole and refused below, so that no cut DOI is returned.
        if (!preg_match('/(doi:\s*|https?:\/\/(?:dx\.|www\.)?doi\.org\/)(10[.][0-9]{4,}\/(?:[^\s"<>]|<(?:[a-z]?[0-9][\w-]*)?:[\w:-]*>)+)/i', $rawCitation, $matches)) {
            return null;
        }
        $isLink = stripos($matches[1], 'http') === 0;
        $doi = $isLink ? rawurldecode($matches[2]) : $matches[2];
        // DOIs may contain these characters, so only a ")" or "]" closing a bracket opened before the DOI is removed
        while ($doi !== '') {
            $char = substr($doi, -1);
            $closesOuterBracket = ($char === ')' && substr_count($doi, ')') > substr_count($doi, '('))
                || ($char === ']' && substr_count($doi, ']') > substr_count($doi, '['));
            if (!in_array($char, ['.', ',', ';', ':']) && !$closesOuterBracket) {
                break;
            }
            $doi = substr($doi, 0, -1);
        }
        $doi = trim($doi, ' ./');
        return preg_match('/^10[.][0-9]{4,}\/[^\s"<>]+$/iu', $doi) ? $doi : null;
    }

    /**
     * Are Crossref username and password set in Crossref plugin
     */
    public function hasCrossrefCredentials(?int $contextId = null): bool
    {
        if (!isset($contextId)) {
            $contextId = $this->getCurrentContextId();
        }
        // If crossref plugin is set i.e. the crossref credentials exist we can assume that DOI plugin is set correctly
        $crossrefPlugin = PluginRegistry::getPlugin('generic', 'crossrefplugin');
        return $crossrefPlugin && strlen((string) $crossrefPlugin->getSetting($contextId, 'username')) > 0 && strlen((string) $crossrefPlugin->getSetting($contextId, 'password')) > 0;
    }

    /**
     * Are citations submission metadata enabled in this journal
     */
    public function citationsEnabled(?int $contextId = null): bool
    {
        if (!isset($contextId)) {
            $contextId = $this->getCurrentContextId();
        }
        $contextDao = Application::getContextDAO();
        $context = $contextDao->getById($contextId);
        return !empty($context->getData('citations'));
    }

    /**
     * Get citations diagnostic ID setting name.
     */
    public function getCitationsDiagnosticIdSettingName(): string
    {
        return 'crossref::citationsDiagnosticId';
    }

    /**
     * Get citation crossref DOI setting name.
     */
    public function getCitationDoiSettingName(): string
    {
        return 'crossref::doi';
    }

    /**
     * Get setting name, that defines if the scheduled task for the automatic check
     * of the found Crossref citations DOIs should be run, if set up so in the plugin settings.
     */
    public function getAutoCheckSettingName(): string
    {
        return 'crossref::checkCitationsDOIs';
    }

    /**
     * Retrieve all submissions that should be automatically checked for the found Crossref citations DOIs.
     *
     * @return Submission[]
     */
    public function getSubmissionsToCheck(Context $context): array
    {
        // Retrieve all published articles with their DOIs depositted together with the references.
        // i.e. with the citations diagnostic ID setting
        $submissionIds = Repo::submission()->getIdsBySetting($this->getAutoCheckSettingName(), true, $context->getId())->toArray();
        $submissions = array_map(function ($submissionId) {
            return Repo::submission()->get($submissionId);
        }, $submissionIds);

        return array_filter($submissions, function ($submission) {
            return $submission->getData('status') === Submission::STATUS_PUBLISHED;
        });
    }

    /**
     * Get found Crossref references DOIs for the given publication DOI.
     */
    public function considerFoundCrossrefReferencesDOIs(Publication $publication): void
    {
        $doi = urlencode($publication->getDoi());
        if (empty($doi)) {
            return;
        }

        $citationDao = DAORegistry::getDAO('CitationDAO'); /** @var CitationDAO $citationDao */
        $citations = $citationDao->getByPublicationId($publication->getId())->toAssociativeArray();

        $citationsToCheck = [];
        foreach ($citations as $citation) { /** @var Citation $citation */
            if (!$citation->getData($this->getCitationDoiSettingName())) {
                $citationsToCheck[$citation->getId()] = $citation;
            }
        }
        if (empty($citationsToCheck)) {
            return;
        }

        $citationsToCheckKeys = array_keys($citationsToCheck);

        $submission = Repo::submission()->get($publication->getData('submissionId'));

        $matchedReferences = $this->getResolvedRefs($doi, $submission->getData('contextId'));
        if ($matchedReferences) {
            $filteredMatchedReferences = array_filter(
                $matchedReferences,
                fn ($value) => in_array($value['key'], $citationsToCheckKeys)
            );

            foreach ($filteredMatchedReferences as $matchedReference) {
                $citation = $citationsToCheck[$matchedReference['key']];
                $citation->setData($this->getCitationDoiSettingName(), $matchedReference['doi']);
                $citationDao->updateObject($citation);
            }

            // remove auto check setting
            $submission->setData($this->getAutoCheckSettingName(), null);
            Repo::submission()->edit($submission, []);
        }
    }

    /**
     * Use Crossref API to get the references DOIs for the the given article DOI.
     */
    protected function getResolvedRefs(string $doi, int $contextId): ?array
    {
        $matchedReferences = null;

        PluginRegistry::loadCategory('generic'); // This is maybe not needed in 3.6 if we take care that generic plugins are always loaded
        $crossrefPlugin = PluginRegistry::getPlugin('generic', 'crossrefplugin');
        $username = $crossrefPlugin->getSetting($contextId, 'username');
        $password = $crossrefPlugin->getSetting($contextId, 'password');

        // Use a different endpoint for testing and production.
        $isTestMode = $crossrefPlugin->getSetting($contextId, 'testMode') == 1;
        $endpoint = ($isTestMode ? self::CROSSREF_API_REFS_URL_DEV : self::CROSSREF_API_REFS_URL);

        $url = $endpoint . '?doi=' . $doi . '&usr=' . $username . '&pwd=' . $password;

        $httpClient = Application::get()->getHttpClient();
        try {
            $response = $httpClient->request('POST', $url);
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            return null;
        }

        if ($response?->getStatusCode() == 200) {
            $response = json_decode($response->getBody(), true);
            $matchedReferences = $response['matched-references'];
        }

        return $matchedReferences;
    }
}

if (!PKP_STRICT_MODE) {
    class_alias('\APP\plugins\generic\crossrefReferenceLinking\CrossrefReferenceLinkingPlugin', '\CrossrefReferenceLinkingPlugin');
}
