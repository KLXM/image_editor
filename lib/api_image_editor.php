<?php

use Klxm\ImageEditor\ImageEditor;
use Klxm\ImageEditor\Logo;
use Klxm\ImageEditor\Texts;

/**
 * Laden und Speichern für die Dialoge: `?rex-api-call=image_editor&_csrf_token=…`
 * (POST: file, action=info|save|adjust|crop). Auch im Frontend aufrufbar (published) – nur mit Backend-Sitzung und
 * Recht auf die Kategorie des Mediums.
 */
class rex_api_image_editor extends rex_api_function
{
    protected $published = true;

    public function execute()
    {
        try {
            $user = rex::getUser() ?? rex_backend_login::createUser();
            if (!$user) {
                throw new RuntimeException(rex_i18n::rawMsg('image_editor_error_login'), 403);
            }
            $file = rex_post('file', 'string', '');
            $media = rex_media::get($file);
            if (!$media) {
                throw new RuntimeException(rex_i18n::rawMsg('image_editor_error_not_found'), 404);
            }
            $perm = $user->getComplexPerm('media');
            if (!$perm instanceof rex_media_perm || !$perm->hasCategoryPerm($media->getCategoryId())) {
                throw new RuntimeException(rex_i18n::rawMsg('image_editor_error_no_permission'), 403);
            }
            $data = match (rex_post('action', 'string', 'info')) {
                'save' => ImageEditor::save($file, json_decode(rex_post('ops', 'string', ''), true) ?? []),
                'adjust' => ImageEditor::saveAdjust($file, rex_post('fx', 'string', ''), json_decode(rex_post('focus', 'string', ''), true), rex_post('fit', 'string', 'cover')),
                'focus' => ImageEditor::saveFocus($file, json_decode(rex_post('focus', 'string', 'null'), true)),
                'logo' => Logo::info($file),
                'logo_save' => Logo::save($file, json_decode(rex_post('settings', 'string', 'null'), true)),
                'reset' => ImageEditor::reset($file),
                'crop' => ImageEditor::saveCrop($file, rex_post('ratio', 'string', ''), json_decode(rex_post('rect', 'string', 'null'), true)),
                default => ImageEditor::info($file),
            };
            self::send(['ok' => true, 'item' => $data] + self::texts());
        } catch (Throwable $e) {
            $code = (int) $e->getCode();
            self::send(['ok' => false, 'error' => $e->getMessage()] + self::texts(), $code >= 400 && $code < 600 ? $code : 400);
        }
    }

    /** @return array<string, mixed> */
    private static function texts(): array
    {
        return '' !== rex_post('i18n', 'string', '') ? ['i18n' => Texts::all()] : [];
    }

    /** @param array<string, mixed> $data */
    private static function send(array $data, int $status = 200): never
    {
        rex_response::cleanOutputBuffers();
        rex_response::setStatus(match ($status) {
            403 => rex_response::HTTP_FORBIDDEN, 404 => rex_response::HTTP_NOT_FOUND, 200 => rex_response::HTTP_OK, default => '400 Bad Request',
        });
        rex_response::sendJson($data);
        exit;
    }
}
