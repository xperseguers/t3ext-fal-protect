<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\FalProtect\Middleware;

use Causal\FalProtect\Event\SecurityCheckEvent;
use Causal\FalProtect\Stream\FileStream;
use Causal\FalProtect\Stream\LegacyFileStream;
use Causal\FalProtect\Utility\AccessSecurity;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Resource\FileInterface;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ProcessedFile;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;
use TYPO3\CMS\Frontend\Controller\ErrorController;

/**
 * Class FileMiddleware
 */
class FileMiddleware implements MiddlewareInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private StorageRepository $storageRepository
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $typo3Version = (new Typo3Version())->getMajorVersion();

        // Respect encoded file names like "sonderzeichenäöü.png" with configurations like [SYS][systemLocale] = "de_DE.UTF8" && [SYS][UTF8filesystem] = "true"
        $target = $this->getTarget($request);

        $file = null;
        // Filter out what is obviously the root page or an non-authorized file name
        if ($target !== '/' && $this->isValidTarget($target)) {
            try {
                if ($typo3Version >= 14) {
                    $storage = $this->storageRepository->getStorageObject(0, [], $target);
                    $file = $storage->getFileByIdentifier($target);
                } else {
                    $file = GeneralUtility::makeInstance(ResourceFactory::class)->getFileObjectByStorageAndIdentifier(0, $target);
                }
            } catch (\Exception $e) {
                // Nothing to do
            }
        }
        if ($file !== null) {
            $frontendUser = $request->getAttribute('frontend.user');

            $maxAge = 14400;    // TODO: make this somehow configurable?
            $isAccessible = $this->isFileAccessible($request, $file, $frontendUser, $maxAge)
                || $this->isFileAccessibleBackendUser($file);

            $eventDispatcher = GeneralUtility::makeInstance(EventDispatcherInterface::class);
            $securityCheckEvent = GeneralUtility::makeInstance(SecurityCheckEvent::class, $file, $isAccessible);
            $eventDispatcher->dispatch($securityCheckEvent);
            $isAccessible = $securityCheckEvent->isAccessible();

            $settings = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('fal_protect') ?? [];
            if (!$isAccessible) {
                if ((bool)($settings['return_403'] ?? false)) {
                    $this->accessDeniedAction($request);
                }
                $this->pageNotFoundAction($request);
            }

            $fileName = $file->getForLocalProcessing(false);
            if (!is_readable($fileName)) {
                // This may happen, e.g., if the FAL database is out-of-sync with the file system
                $this->pageNotFoundAction($request);
            }

            $headers = [];
            $headers['Content-Type'] = $file->getMimeType();
            if ($maxAge > 0) {
                $headers['Cache-Control'] = 'public, max-age=' . $maxAge;
            } else {
                $headers['Cache-Control'] = implode(', ', [
                    'no-store',
                    'no-cache',
                    'must-revalidate',
                    'max-age=0',
                    'post-check=0',
                    'pre-check=0',
                ]);
                $headers['Pragma'] = 'no-cache';
            }

            $settings = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('fal_protect') ?? [];
            if ((bool)($settings['content_security_policy'] ?? true)) {
                $headers['Content-Security-Policy'] = $this->getContentSecurityPolicy($fileName);
            }

            $lastModified = (int)filemtime($fileName);
            $headers['Last-Modified'] = gmdate('D, d M Y H:i:s', $lastModified) . ' GMT';
            // Answered here for every delivery mode: Apache does not re-evaluate conditional
            // requests after an X-Sendfile handover
            if ($this->isNotModified($request, $lastModified)) {
                return new Response('php://temp', 304, $headers);
            }

            $serverResponse = $this->createServerDeliveryResponse(
                (string)($settings['delivery'] ?? 'php'),
                (string)($settings['delivery_internal_location'] ?? '/_fal_protect_internal/'),
                $fileName,
                $headers
            );
            if ($serverResponse !== null) {
                return $serverResponse;
            }

            if ($typo3Version >= 14) {
                $stream = new FileStream($fileName);
            } else {
                $stream = new LegacyFileStream($fileName);
            }
            return new Response($stream, 200, $headers);
        }

        return $handler->handle($request);
    }

    /**
     * Requests to protected files are answered by TYPO3, so the headers of the .htaccess file
     * TYPO3 creates in /fileadmin/ no longer apply. This returns the same policies, which keep
     * uploaded HTML and SVG files from running scripts in the context of the website.
     *
     * @param string $fileName
     * @return string
     * @see EXT:install/Resources/Private/FolderStructureTemplateFiles/resources-root-htaccess
     */
    protected function getContentSecurityPolicy(string $fileName): string
    {
        switch (strtolower(pathinfo($fileName, PATHINFO_EXTENSION))) {
            case 'pdf':
                // Strict rules block Safari showing PDF documents
                return "default-src 'self' 'unsafe-inline'; script-src 'none'; object-src 'self'; plugin-types application/pdf;";
            case 'svg':
                // Allows using inline styles when serving SVG files
                return "default-src 'self'; script-src 'none'; style-src 'unsafe-inline'; object-src 'none'; sandbox;";
            default:
                return "default-src 'self'; script-src 'none'; style-src 'none'; object-src 'none'; sandbox;";
        }
    }

    /*
     * Hands the transfer of an authorized file over to the web server, so that the PHP worker
     * is released as soon as the access check is done instead of being held for the whole
     * download. Returns null if the file has to be streamed by PHP.
     *
     * @param string $delivery One of "php", "x-sendfile" or "x-accel-redirect"
     * @param string $internalLocation Nginx location marked as "internal" that maps to the public path
     * @param string $fileName Absolute path of the file
     * @param array<string, string> $headers
     * @return ResponseInterface|null
     */
    protected function createServerDeliveryResponse(
        string $delivery,
        string $internalLocation,
        string $fileName,
        array $headers
    ): ?ResponseInterface {
        switch ($delivery) {
            case 'x-sendfile':
                // mod_xsendfile checks the path against XSendFilePath after resolving it, so
                // symlinks (e.g., a shared fileadmin of a deployment tool) must be resolved here
                $realPath = realpath($fileName);
                if ($realPath === false) {
                    return null;
                }
                $headers['X-Sendfile'] = $realPath;
                return new Response('php://temp', 200, $headers);

            case 'x-accel-redirect':
                $publicPath = Environment::getPublicPath() . '/';
                if ($internalLocation === '' || !str_starts_with($fileName, $publicPath)) {
                    return null;
                }
                $relativePath = substr($fileName, strlen($publicPath));
                $headers['X-Accel-Redirect'] = '/' . trim($internalLocation, '/') . '/'
                    . implode('/', array_map('rawurlencode', explode('/', $relativePath)));
                return new Response('php://temp', 200, $headers);
        }

        return null;
    }

    protected function isNotModified(ServerRequestInterface $request, int $lastModified): bool
    {
        $ifModifiedSince = $request->getHeaderLine('If-Modified-Since');
        if ($ifModifiedSince === '') {
            return false;
        }
        $since = strtotime($ifModifiedSince);
        return $since !== false && $lastModified <= $since;
    }

    /**
     * @param string $target
     * @return bool
     * @see \TYPO3\CMS\Core\Resource\Security\FileNameValidator::isValid()
     */
    protected function isValidTarget(string $target): bool
    {
        if (isset($GLOBALS['TYPO3_CONF_VARS']['BE']['fileDenyPattern'])) {
            $fileDenyPattern = $GLOBALS['TYPO3_CONF_VARS']['BE']['fileDenyPattern'];
        } else {
            /** Borrowed from @see \TYPO3\CMS\Core\Resource\Security\FileNameValidator::DEFAULT_FILE_DENY_PATTERN */
            $fileDenyPattern = '\\.(php[3-8]?|phpsh|phtml|pht|phar|shtml|cgi)(\\..*)?$|\\.pl$|^\\.htaccess$';
        }

        if (preg_match('/[[:cntrl:]]/', $target) !== 0) {
            return false;
        }
        // Like core, the deny pattern applies to the name of the file and not to its whole path,
        // otherwise anchored rules such as "^\.htaccess$" could never match
        if ($target !== '' && $fileDenyPattern !== ''
            && preg_match('/(?:' . $fileDenyPattern . ')/iu', basename($target)) !== 0) {
            return false;
        }
        return true;
    }

    /**
     * Returns the requested path, relative to the TYPO3 root (and not to the web server's document root).
     *
     * If TYPO3 is installed within a subdirectory of the document root, e.g., "/abc/", then the
     * requested path "/abc/fileadmin/test.pdf" is mapped to the FAL identifier "/fileadmin/test.pdf".
     */
    protected function getTarget(ServerRequestInterface $request): string
    {
        $target = urldecode($request->getUri()->getPath());

        $sitePath = $request->getAttribute('normalizedParams')?->getSitePath() ?? '/';
        if ($sitePath !== '/') {
            if ($target === rtrim($sitePath, '/')) {
                return '/';
            }
            if (str_starts_with($target, $sitePath)) {
                $target = '/' . substr($target, strlen($sitePath));
            }
        }

        return $target;
    }

    /**
     * Checks whether a given file is accessible by current authenticated user.
     *
     * @param ServerRequestInterface $request
     * @param FileInterface $file
     * @param FrontendUserAuthentication $user
     * @param int &$maxAge
     * @return bool
     */
    protected function isFileAccessible(
        ServerRequestInterface $request,
        FileInterface $file,
        FrontendUserAuthentication $user,
        int &$maxAge
    ): bool {
        // This check is supposed to never succeed if the processed folder is properly
        // checked at the Web Server level to allow direct access
        if ($file->getStorage()->isWithinProcessingFolder($file->getIdentifier())) {
            if ($file instanceof ProcessedFile) {
                return $this->isFileAccessible($request, $file->getOriginalFile(), $user, $maxAge);
            }
            return true;
        }

        // Normally done in Middleware typo3/cms-frontend/prepare-tsfe-rendering, but we want
        // to be as lightweight as possible:
        $user->fetchGroupData($request);

        return AccessSecurity::isFileAccessible($file, $maxAge);
    }

    /**
     * Checks whether a given file is accessible by current authenticated backend user.
     *
     * @param FileInterface $file
     * @return bool
     */
    protected function isFileAccessibleBackendUser(FileInterface $file): bool
    {
        // No BE user auth
        if ((new Typo3Version())->getMajorVersion() >= 13) {
            if (!($GLOBALS['BE_USER'] instanceof \TYPO3\CMS\Frontend\Authentication\FrontendBackendUserAuthentication)) {
                return false;
            }
        } else {
            if (!($GLOBALS['BE_USER'] instanceof \TYPO3\CMS\Backend\FrontendBackendUserAuthentication)) {
                return false;
            }
        }

        // Not logged in
        if (!is_array($GLOBALS['BE_USER']->user)) {
            return false;
        }

        if ($GLOBALS['BE_USER']->isAdmin()) {
            return true;
        }

        // Handle processed files with original folder access
        if ($file instanceof ProcessedFile) {
            $file = $file->getOriginalFile();
        }

        foreach ($GLOBALS['BE_USER']->getFileMountRecords() as $fileMount) {
            /** @var Folder $fileMountObject */
            $fileMountObject = GeneralUtility::makeInstance(ResourceFactory::class)->getFolderObjectFromCombinedIdentifier($fileMount['identifier']);
            if ($fileMountObject->getStorage()->getUid() === $file->getStorage()->getUid()) {
                if ($this->isFileInFolderOrSubFolder($fileMountObject, $file)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function pageNotFoundAction(ServerRequestInterface $request, string $message = 'Not Found'): void
    {
        $response = GeneralUtility::makeInstance(ErrorController::class)->pageNotFoundAction($request, $message);

        throw new ImmediateResponseException($response, 1604918043);
    }

    protected function accessDeniedAction(ServerRequestInterface $request, string $message = 'Forbidden'): void
    {
        $response = GeneralUtility::makeInstance(ErrorController::class)->accessDeniedAction($request, $message);

        throw new ImmediateResponseException($response, 1604918043);
    }

    protected function isFileInFolderOrSubFolder(Folder $folder, FileInterface $file)
    {
        foreach ($folder->getFiles() as $folderFiles) {
            if ($folderFiles->getUid() === $file->getUid()) {
                return true;
            }
        }
        foreach ($folder->getSubfolders() as $subfolder) {
            if ($this->isFileInFolderOrSubFolder($subfolder, $file)) {
                return true;
            }
        }
        return false;
    }
}
