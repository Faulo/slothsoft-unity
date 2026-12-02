<?php
declare(strict_types = 1);
namespace Slothsoft\Unity\Assets\Project;

use Slothsoft\Core\IO\Sanitizer\StringSanitizer;
use Slothsoft\Farah\Module\Asset\ParameterFilterStrategy\AbstractMapParameterFilter;

/**
 * Defines Farah URL parameters for project setting lookup requests.
 *
 * @author Daniel Schulz
 * @since 2022-07-11
 * @internal
 */
final class SettingParameters extends AbstractMapParameterFilter {
    
    /** @return array<string, \Slothsoft\Core\IO\Sanitizer\SanitizerInterface> */
    protected function createValueSanitizers(): array {
        return [
            'workspace' => new StringSanitizer(''),
            'name' => new StringSanitizer('')
        ];
    }
}
