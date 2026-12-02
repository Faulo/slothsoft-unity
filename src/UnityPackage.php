<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Slothsoft\Core\FileSystem;
use Slothsoft\Core\Configuration\FileConfigurationField;

/**
 * Represents a Unity package and creates temporary projects that install it locally.
 *
 * @author Daniel Schulz
 * @since 2022-08-13
 */
final class UnityPackage {
    
    public const ENV_EMPTY_MANIFEST = 'UNITY_EMPTY_MANIFEST';
    
    private static function emptyManifestFile(): FileConfigurationField {
        static $field;
        if ($field === null) {
            $field = new FileConfigurationField();
        }
        return $field;
    }
    
    public static function setEmptyManifestFile(string $value): void {
        self::emptyManifestFile()->setValue($value);
    }
    
    public static function getEmptyManifestFile(): string {
        $file = getenv(self::ENV_EMPTY_MANIFEST);
        if ($file and is_file($file)) {
            return $file;
        }
        
        return self::emptyManifestFile()->getValue();
    }
    
    /** @internal */
    const PACKAGES_DIRECTORY = DIRECTORY_SEPARATOR . 'Packages' . DIRECTORY_SEPARATOR;
    
    /** @internal */
    const MANIFEST_FILE = DIRECTORY_SEPARATOR . 'Packages' . DIRECTORY_SEPARATOR . 'manifest.json';
    
    private UnityPackageInfo $info;
    
    private UnityEditor $editor;
    
    /** @internal */
    public function __construct(UnityPackageInfo $info, UnityEditor $editor) {
        $this->info = $info;
        $this->editor = $editor;
    }
    
    /** @internal */
    public function __toString(): string {
        return $this->info->path;
    }
    
    /** @internal */
    public function createEmptyProject(string $path): UnityProject {
        $this->ensureEditorIsInstalled();
        
        $project = $this->editor->createEmptyProject($path, false);
        
        $path = $project->getProjectPath();
        
        FileSystem::copy(self::getEmptyManifestFile(), $path . self::MANIFEST_FILE);
        
        FileSystem::copy($this->info->path, $path . self::PACKAGES_DIRECTORY . $this->info->getPackageName());
        
        return $project;
    }
    
    /** @internal */
    public function getEditorVersion(): string {
        return $this->editor->version;
    }
    
    /** @internal */
    public function ensureEditorIsInstalled(): bool {
        return $this->editor->isInstalled() or $this->editor->install();
    }
    
    /** @internal */
    public function ensureEditorIsLicensed(string $projectPath): bool {
        return $this->editor->isLicensed($projectPath) or $this->editor->license($projectPath);
    }
}
