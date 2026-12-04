<?php

namespace App\Support\AMS;

use App\Models\PORTAL\PortalUserDet;
use Illuminate\Support\Facades\Blade;

/**
 * Renders an AMS notification/approval template for a given sender/recipient.
 *
 * Supports both placeholder styles used by AMS:
 *  - str_replace style: {{fullname}}, {{recipient_fullname}}, {{linkapproval}}
 *  - Blade style: {{$fullname}}, {{$recipient_fullname}}, @foreach($item_det ...)
 */
final class ApprovalContentRenderer
{
    public static function render(
        ?string $content,
        ?string $fromUsername,
        ?string $toUsername,
        array $params = []
    ): string {
        $content = (string) $content;

        if (trim($content) === '') {
            return '';
        }

        $from = $fromUsername
            ? PortalUserDet::where('u_username', $fromUsername)->first()
            : null;
        $to = $toUsername
            ? PortalUserDet::where('u_username', $toUsername)->first()
            : null;

        $vars = array_merge([
            'recipient_fullname' => $to
                ? trim("{$to->pud_first_name} {$to->pud_last_name}")
                : (string) $toUsername,
            'fullname' => $from
                ? trim("{$from->pud_first_name} {$from->pud_last_name}")
                : (string) $fromUsername,
        ], $params);

        // str_replace style placeholders ({{name}}).
        foreach ($vars as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $content = str_replace('{{' . $key . '}}', (string) $value, $content);
            }
        }

        // Blade style placeholders ({{$name}} / loops).
        if (
            str_contains($content, '{{$')
            || str_contains($content, '@foreach')
            || str_contains($content, '@forelse')
        ) {
            $renderParams = $vars;

            preg_match_all('/\$(?!\d)[A-Za-z_][A-Za-z0-9_]*/', $content, $matches);

            foreach (array_unique($matches[0]) as $varRef) {
                $name = substr($varRef, 1);

                if (!array_key_exists($name, $renderParams)) {
                    $renderParams[$name] = str_contains($content, '@foreach(' . $varRef . ' ')
                        || str_contains($content, '@forelse(' . $varRef . ' ')
                        ? []
                        : '';
                }
            }

            $content = Blade::render($content, $renderParams);
        }

        return $content;
    }
}
