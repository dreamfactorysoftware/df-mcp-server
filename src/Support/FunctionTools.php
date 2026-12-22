<?php

declare(strict_types=1);

namespace DreamFactory\Core\McpServer\Support;

use DreamFactory\Core\Utility\ScriptingSetting;

/**
 * Function custom tools (JavaScript run by the data daemon) and DF_SCRIPTING_DISABLE. While the setting turns off
 * all scripting, function tools are not sent to the daemon and enabled ones are not saved.
 */
final class FunctionTools
{
    /**
     * Whether a tool definition is a function tool, the way the data daemon decides it: tool_type "function", or a
     * function body without a URL.
     */
    public static function isFunctionTool(array $tool): bool
    {
        $function = $tool['function'] ?? null;

        return ($tool['tool_type'] ?? null) === 'function' ||
            (empty($tool['url']) && (is_string($function) ? '' !== $function : !empty($function)));
    }

    /**
     * A service configuration with the custom tools that are available: all of them, or all but the function tools
     * while all scripting is disabled for this instance.
     */
    public static function withAvailableTools(array $config): array
    {
        $tools = $config['custom_tools'] ?? null;
        if (empty($tools) || !is_array($tools)) {
            return $config;
        }
        $kept = array_filter($tools, fn ($tool) => !is_array($tool) || !self::isFunctionTool($tool));
        if (count($kept) !== count($tools) && ScriptingSetting::allDisabled()) {
            $config['custom_tools'] = array_values($kept);
        }

        return $config;
    }

    /**
     * Refuses enabled function tools in a list being saved while all scripting is disabled for this instance.
     * Tools are read the way McpCustomTool::syncToolsForService() stores them; a tool without "enabled" counts as
     * enabled.
     *
     * @throws \DreamFactory\Core\Exceptions\ServiceUnavailableException
     */
    public static function checkAvailable($tools): void
    {
        if (empty($tools) || !is_array($tools) || !ScriptingSetting::allDisabled()) {
            return;
        }

        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            if (!isset($tool['tool_type']) && isset($tool['type'])) {
                $tool['tool_type'] = $tool['type'];
            }
            if (empty($tool['tool_type'])) {
                $tool['tool_type'] = (!empty($tool['function']) && empty($tool['url'])) ? 'function' : 'api';
            }
            $enabled = !array_key_exists('enabled', $tool) ||
                (bool) filter_var($tool['enabled'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($enabled && self::isFunctionTool($tool)) {
                ScriptingSetting::check(
                    'A function tool' . (is_string($tool['name'] ?? null) ? " ({$tool['name']})" : ''),
                    'Save it with enabled set to false, or remove it.'
                );
            }
        }
    }
}
