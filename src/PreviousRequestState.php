<?php

declare(strict_types=1);

namespace Lsr\Core;

use Lsr\Interfaces\RequestInterface;
use Lsr\Interfaces\SessionInterface;

/**
 * Scalar request state that may safely cross a redirect through session flash storage.
 *
 * @internal
 */
final class PreviousRequestState
{
    public const string FLASH_KEY = 'fromRequest';

    /**
     * @return array{
     *     errors:string[],
     *     notices:array<string|array{title?:string,content:string,type?:string}>
     * }
     */
    public static function capture(RequestInterface $request): array {
        return [
            'errors' => $request->getPassErrors(),
            'notices' => $request->getPassNotices(),
        ];
    }

    /**
     * Restore the state a redirect passed to this request, then consume it, so it reaches only this request.
     *
     * The session implementations in use do not delete a flash value when it is read.
     */
    public static function restoreFromSession(SessionInterface $session, RequestInterface $request): void {
        $state = $session->getFlash(self::FLASH_KEY);
        if ($state === null) {
            return;
        }
        self::restore($request, $state);
        $session->flash(self::FLASH_KEY, null);
    }

    public static function restore(RequestInterface $request, mixed $state): void {
        if ( ! is_array($state)) {
            return;
        }

        $errors = $state['errors'] ?? [];
        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (is_string($error)) {
                    $request->addError($error);
                }
            }
        }

        $notices = $state['notices'] ?? [];
        if (is_array($notices)) {
            foreach ($notices as $notice) {
                if (is_string($notice)) {
                    $request->addNotice($notice);
                    continue;
                }
                if (
                    is_array($notice)
                    && isset($notice['content'])
                    && is_string($notice['content'])
                    && ( ! isset($notice['title']) || is_string($notice['title']))
                    && ( ! isset($notice['type']) || is_string($notice['type']))
                ) {
                    /** @var array{title?:string,content:string,type?:string} $notice */
                    $request->addNotice($notice);
                }
            }
        }
    }
}
