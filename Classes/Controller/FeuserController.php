<?php

declare(strict_types=1);

/*
 * This file is developed by evoWeb.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */

namespace Evoweb\SfRegister\Controller;

use Evoweb\SfRegister\Controller\Event\InitializeActionEvent;
use Evoweb\SfRegister\Controller\Event\OverrideSettingsEvent;
use Evoweb\SfRegister\Domain\Model\FrontendUser;
use Evoweb\SfRegister\Domain\Repository\FrontendUserRepository;
use Evoweb\SfRegister\Property\TypeConverter\DateTimeConverter;
use Evoweb\SfRegister\Property\TypeConverter\UploadedFileReferenceConverter;
use Evoweb\SfRegister\Services\File as FileService;
use Evoweb\SfRegister\Services\ModifyValidator;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Crypto\HashAlgo;
use TYPO3\CMS\Core\Crypto\PasswordHashing\PasswordHashFactory;
use TYPO3\CMS\Core\Exception\Crypto\InvalidHashStringException;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\View\ViewInterface;
use TYPO3\CMS\Extbase\Attribute;
use TYPO3\CMS\Extbase\Http\ForwardResponse;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Mvc\Controller\Arguments;
use TYPO3\CMS\Extbase\Mvc\Exception\InvalidArgumentNameException;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\RequestInterface;
use TYPO3\CMS\Extbase\Persistence\Exception\IllegalObjectTypeException;
use TYPO3\CMS\Extbase\Persistence\Exception\UnknownObjectException;
use TYPO3\CMS\Extbase\Persistence\Generic\PersistenceManager;
use TYPO3\CMS\Extbase\Property\PropertyMappingConfiguration;
use TYPO3\CMS\Extbase\Property\TypeConverter\PersistentObjectConverter;
use TYPO3\CMS\Extbase\Security\HashScope;
use TYPO3\CMS\Fluid\View\FluidViewAdapter;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * A frontend user controller containing common methods
 */
class FeuserController extends ActionController
{
    protected string $controller = '';

    /**
     * @var string[]
     */
    protected array $ignoredActions = [];

    /**
     * @var FluidViewAdapter
     */
    protected ViewInterface $view;

    /**
     * The current request.
     */
    protected RequestInterface $request;

    protected ?ResponseInterface $initializeResponse = null;

    public function __construct(
        protected ModifyValidator $modifyValidator,
        protected FileService $fileService,
        protected FrontendUserRepository $userRepository,
    ) {}

    protected function getErrorFlashMessage(): bool
    {
        // Disable flash messages
        return false;
    }

    protected function initializeActionMethodValidators(): void
    {
        $this->modifySettingsBeforeActionMethodValidators();

        if (
            $this->modifyValidator->shouldValidationBeModified(
                $this,
                $this->settings,
                $this->request,
                $this->actionMethodName,
                $this->ignoredActions,
            )
        ) {
            $this->arguments = $this->modifyValidator->modifyArgumentValidators(
                $this,
                $this->settings,
                $this->request,
                $this->arguments,
                $this->getArgumentNamesWithIgnoredValidation(),
            );
        } else {
            parent::initializeActionMethodValidators();
        }
    }

    /**
     * @return string[]
     */
    protected function getArgumentNamesWithIgnoredValidation(): array
    {
        $method = $this->reflectionService->getClassSchema(static::class)->getMethod($this->actionMethodName);

        $argumentNames = [];
        foreach ($this->arguments->getArgumentNames() as $argumentName) {
            if ($method->getParameter((string)$argumentName)->ignoreValidation()) {
                $argumentNames[] = (string)$argumentName;
            }
        }
        return $argumentNames;
    }

    /**
     * @throws \Exception
     */
    protected function modifySettingsBeforeActionMethodValidators(): void
    {
        /** @var ExtbaseRequestParameters $extbaseAttribute */
        $extbaseAttribute = $this->request->getAttribute('extbase');
        $this->settings['hasOriginalRequest'] = $extbaseAttribute->getOriginalRequest() !== null;

        if (!is_array($this->settings['fields']['selected'] ?? [])) {
            $this->settings['fields']['selected'] = explode(',', $this->settings['fields']['selected']);
        }
        if (!is_array($this->settings['fields']['selected'] ?? false)) {
            $this->settings['fields']['selected'] = [];
        }
        if (in_array('usergroup', $this->settings['fields']['selected'])) {
            throw new \Exception('Selecting "usergroup" in frontend isn\'t supported.');
        }
    }

    protected function initializeActionMethodArguments(): void
    {
        if (!isset($this->arguments)) {
            $this->arguments = GeneralUtility::makeInstance(Arguments::class);
        }

        // Convert image if the type is UploadedFile to array
        if ($this->request->hasArgument('user')) {
            $user = $this->request->getArgument('user');
            if (is_array($user) && is_array($user['image'] ?? false) && !empty($user['image'])) {
                array_walk($user['image'], function (&$image) {
                    if ($image instanceof UploadedFile) {
                        $image = [
                            'name' => $image->getClientFilename(),
                            'tmp_name' => $image->getTemporaryFileName(),
                            // @extensionScannerIgnoreLine
                            'size' => $image->getSize(),
                            'error' => $image->getError(),
                            'type' => $image->getClientMediaType(),
                        ];
                    }
                });
                $this->request = $this->request->withArgument('user', $user);
            }
        }

        parent::initializeActionMethodArguments();

        /** @var ContentObjectRenderer $currentContentObject */
        $currentContentObject = $this->request->getAttribute('currentContentObject');
        $event = new OverrideSettingsEvent(
            $this->settings,
            $this->getControllerName(),
            $currentContentObject,
        );
        $this->eventDispatcher->dispatch($event);
        $this->settings = $event->getSettings();
    }

    public function getControllerName(): string
    {
        preg_match('/Feuser(?<controller>.*)Controller/', static::class, $matches);
        return $matches['controller'] ?? '';
    }

    protected function initializeAction(): void
    {
        $this->setTypeConverter();

        if ($this->settings['processInitializeActionEvent'] ?? false) {
            $event = new InitializeActionEvent($this, $this->settings, null);
            $this->eventDispatcher->dispatch($event);
            $this->initializeResponse = $event->getResponse();
        }

        if (
            $this->request->getControllerActionName() != 'removeImage'
            && $this->request->hasArgument('removeImage')
            && $this->request->getArgument('removeImage')
        ) {
            $this->initializeResponse = new ForwardResponse('removeImage');
        }
    }

    protected function setTypeConverter(): void
    {
        $argumentName = 'user';
        if ($this->request->hasArgument($argumentName)) {
            $configuration = $this->arguments[$argumentName]->getPropertyMappingConfiguration();
            /** @var array<string, mixed>|FrontendUser $user */
            $user = $this->request->getArgument($argumentName);
            if (is_array($user) || $user instanceof FrontendUser) {
                $this->getPropertyMappingConfiguration($configuration, $user);
            }
        }
    }

    /**
     * @param FrontendUser|array<string, mixed> $userData
     */
    protected function getPropertyMappingConfiguration(
        ?PropertyMappingConfiguration $configuration,
        FrontendUser|array $userData = [],
    ): PropertyMappingConfiguration {
        if (is_null($configuration)) {
            $configuration = GeneralUtility::makeInstance(PropertyMappingConfiguration::class);
        }

        $configuration->allowProperties(...($this->settings['fields']['selected'] ?? []));

        $configuration->setTypeConverterOption(
            PersistentObjectConverter::class,
            (string)PersistentObjectConverter::CONFIGURATION_CREATION_ALLOWED,
            true,
        );

        $confVars = $GLOBALS['TYPO3_CONF_VARS'] ?? [];
        $imageFileExtensions = '';
        if (
            is_array($confVars)
            && is_array($confVars['GFX'] ?? null)
            && is_string($confVars['GFX']['imagefile_ext'] ?? null)
        ) {
            $imageFileExtensions = $confVars['GFX']['imagefile_ext'];
        }

        $configuration->forProperty('image.0')
            ->setTypeConverterOptions(
                UploadedFileReferenceConverter::class,
                [
                    UploadedFileReferenceConverter::CONFIGURATION_FILE_VALIDATORS => $imageFileExtensions,
                    UploadedFileReferenceConverter::CONFIGURATION_UPLOAD_FOLDER
                        => $this->fileService->getTempFolder()->getCombinedIdentifier(),
                ]
            );

        $configuration->forProperty('dateOfBirth')
            ->setTypeConverterOptions(
                DateTimeConverter::class,
                [
                    DateTimeConverter::CONFIGURATION_USER_DATA => $userData,
                ],
            );

        return $configuration;
    }

    /**
     * Initialize a view object to be able to set templateRootPath from flex form
     */
    protected function initializeView(): void
    {
        if (($this->settings['templateRootPath'] ?? '') !== '') {
            $templateRootPath = GeneralUtility::getFileAbsFileName($this->settings['templateRootPath']);
            if (GeneralUtility::isAllowedAbsPath($templateRootPath)) {
                $templatePaths = $this->view->getRenderingContext()->getTemplatePaths();
                $templatePaths->setTemplateRootPaths(
                    array_merge($templatePaths->getTemplateRootPaths(), [$templateRootPath])
                );
            }
        }
    }

    /**
     * Requests submitted by the preview have the preview as referring request,
     * which would validate the originally submitted values again. Values like a
     * captcha can only be validated once, so forwarding to the preview would go
     * back and forth until an InfiniteLoopException is thrown. The form gets
     * displayed instead.
     *
     * The arguments need to be emptied, otherwise the dispatcher passes the user of
     * the current request to the form. The form fields get the submitted values from
     * the original request, which the dispatcher sets to the failed request.
     */
    protected function errorAction(): ResponseInterface
    {
        if ($this->getReferringActionName() === 'preview') {
            $this->addErrorFlashMessage();
            return (new ForwardResponse('form'))
                ->withArguments([])
                ->withArgumentsValidationResult($this->arguments->validate())
                ->withStatus(400);
        }

        return parent::errorAction();
    }

    /**
     * Only the signed referring request is taken into account
     */
    protected function getReferringActionName(): ?string
    {
        /** @var ExtbaseRequestParameters $extbaseRequestParameters */
        $extbaseRequestParameters = $this->request->getAttribute('extbase');
        $referrer = $extbaseRequestParameters->getInternalArgument('__referrer');
        $signedRequest = is_array($referrer) ? ($referrer['@request'] ?? null) : null;
        if (!is_string($signedRequest) || $signedRequest === '') {
            return null;
        }

        try {
            $referringRequest = json_decode(
                $this->hashService->validateAndStripHmac(
                    $signedRequest,
                    HashScope::ReferringRequest->prefix(),
                    HashAlgo::SHA3_256
                ),
                true
            );
        } catch (InvalidHashStringException) {
            return null;
        }
        if (!is_array($referringRequest)) {
            return null;
        }

        $controllerName = $referringRequest['@controller'] ?? null;
        $actionName = $referringRequest['@action'] ?? null;
        return $controllerName === $this->request->getControllerName() && is_string($actionName)
            ? $actionName
            : null;
    }

    protected function callActionMethod(RequestInterface $request): ResponseInterface
    {
        if ($this->initializeResponse) {
            return $this->initializeResponse;
        }
        return parent::callActionMethod($request);
    }

    /**
     * Only the preview form sends a user. Called without one, for example by opening its URL again,
     * the proxy shows the form instead of failing on the missing argument.
     */
    public function proxyAction(
        #[Attribute\IgnoreValidation]
        ?FrontendUser $user = null
    ): ResponseInterface {
        if ($user === null) {
            return new ForwardResponse('form');
        }

        $action = $this->request->hasArgument('form') ? 'form' : 'save';

        return (new ForwardResponse($action))
            ->withArguments(['user' => $user]);
    }

    /**
     * Remove an image and forward to the action where it was called
     *
     * @throws IllegalObjectTypeException
     * @throws InvalidArgumentNameException
     * @throws UnknownObjectException
     */
    protected function removeImageAction(
        #[Attribute\IgnoreValidation]
        FrontendUser $user
    ): ResponseInterface {
        $images = $user->getImage();

        array_walk(
            $images,
            function ($image) use ($user) {
                $this->fileService->removeFile($image);
                $this->removeImageFromUserAndRequest($user);
            }
        );

        $this->request = $this->request->withArgument('removeImage', false);

        /** @var ForwardResponse $response */
        $response = $this->forwardToReferringRequest();
        return $response->withArguments(['user' => $user]);
    }

    /**
     * @throws IllegalObjectTypeException
     * @throws UnknownObjectException
     */
    protected function removeImageFromUserAndRequest(FrontendUser $user): FrontendUser
    {
        if ($user->getUid() !== null) {
            /** @var FrontendUser $localUser */
            $localUser = $this->userRepository->findByIdentifier($user->getUid());
            $localUser->removeImage();
            $this->userRepository->update($localUser);

            $this->persistAll();
        }

        $user->removeImage();

        /** @var array<string, mixed> $requestUser */
        $requestUser = $this->request->getArgument('user');
        if (is_array($requestUser)) {
            $requestUser['image'] = $user->getImage();
        }
        $this->request = $this->request->withArgument('user', $requestUser);

        return $user;
    }

    public function encryptPassword(string $password): string
    {
        try {
            /** @var PasswordHashFactory $passwordHashFactory */
            $passwordHashFactory = GeneralUtility::makeInstance(PasswordHashFactory::class);
            $passwordHash = $passwordHashFactory->getDefaultHashInstance('FE');
            $hashedPassword = $passwordHash->getHashedPassword($password);
        } catch (\Exception) {
            $hashedPassword = null;
        }

        // getHashedPassword() returns null for an empty password; don't store a
        // usable hash for that. Fall back to an unusable value, as on failure.
        return $hashedPassword ?? (string)time();
    }

    protected function persistAll(): void
    {
        /** @var PersistenceManager $persistenceManager */
        $persistenceManager = GeneralUtility::makeInstance(PersistenceManager::class);
        $persistenceManager->persistAll();
    }
}
