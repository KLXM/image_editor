<?php

namespace Klxm\ImageEditor;

use Override;
use Redaxo\Core\ApiFunction\ApiFunction;
use Redaxo\Core\ApiFunction\AsApiFunction;
use Redaxo\Core\ApiFunction\Result;
use Redaxo\Core\Http\Request;
use Redaxo\Core\Http\Response;
use Redaxo\Core\MediaPool\Media;
use Redaxo\Core\MediaPool\MediaPoolPermission;
use Redaxo\Core\Security\BackendLogin;
use Redaxo\Core\Translation\I18n;
use Throwable;

/**
 * Load and save for the editor dialog: `?rex-api-call=image_editor&_csrf_token=…` (POST: file, action=info|save|adjust|crop, ops | fx,focus,fit | ratio,rect).
 * Also callable on the website (published) – only with a backend session and permission for the media pool or the category.
 */
#[AsApiFunction('image_editor')]
final class Api extends ApiFunction
{
    protected bool $published = true;

    #[Override]
    public function execute(): Result
    {
        try {
            $user = BackendLogin::createUser() ?? self::fail(I18n::rawMsg('image_editor_error_login'), 403);
            $file = Request::post('file', 'string', '');
            $media = Media::get($file) ?? self::fail(I18n::rawMsg('image_editor_error_not_found'), 404);
            $perm = $user->getComplexPerm('media');
            if (!$perm instanceof MediaPoolPermission || !$perm->hasCategoryPerm($media->categoryId)) {
                self::fail(I18n::rawMsg('image_editor_error_no_permission'), 403);
            }
            $data = match (Request::post('action', 'string', 'info')) {
                'save' => ImageEditor::save($file, json_decode(Request::post('ops', 'string', ''), true) ?? []),
                'crop' => ImageEditor::saveCrop($file, Request::post('ratio', 'string', ''), json_decode(Request::post('rect', 'string', 'null'), true)),
                'adjust' => ImageEditor::saveAdjust($file, Request::post('fx', 'string', ''), json_decode(Request::post('focus', 'string', ''), true), Request::post('fit', 'string', 'cover'), Request::post('bg', 'string', '')),
                default => ImageEditor::info($file),
            };
            self::send(['ok' => true, 'item' => $data] + (Request::post('i18n', 'string', '') ? ['i18n' => ImageEditorAddon::texts()] : []));
        } catch (Throwable $e) {
            $code = (int) $e->getCode();
            self::send(['ok' => false, 'error' => $e->getMessage()] + (Request::post('i18n', 'string', '') ? ['i18n' => ImageEditorAddon::texts()] : []), $code >= 400 && $code < 600 ? $code : 400);
        }
    }

    private static function fail(string $message, int $code): never
    {
        throw new \RuntimeException($message, $code);
    }

    private static function send(array $data, int $status = 200): never
    {
        while (ob_get_level()) {
            ob_end_clean();
        }
        http_response_code($status);
        Response::sendJson($data);
        exit;
    }
}
