<?php
declare(strict_types = 1);

namespace Slothsoft\Unity;

use Slothsoft\Core\FileSystem;
use Symfony\Component\Process\Process;

/**
 * Wraps one Unity Editor installation and executes batchmode commands.
 *
 * @author Daniel Schulz
 * @since 2020-12-27
 */
final class UnityEditor {
    
    private const LICENSE_SUCCESS_2020 = '[Licensing::Module] Serial number assigned to:';
    
    private const LICENSE_SUCCESS_2019 = 'Next license update check is after';
    
    public UnityHub $hub;
    
    public string $version;
    
    public ?string $executable = null;
    
    public function isInstalled(): bool {
        return is_string($this->executable) and is_file($this->executable);
    }
    
    private const ASSUME_LICENSE = true;
    
    private bool $wasLicensed = self::ASSUME_LICENSE;
    
    public function isLicensed(string $projectPath): bool {
        if (! $this->isInstalled()) {
            return false;
        }
        if (! $this->wasLicensed) {
            $log = $this->execute(false, '-quit', '-projectPath', $projectPath)->getOutput();
            if (str_contains($log, self::LICENSE_SUCCESS_2019)) {
                $this->wasLicensed = true;
            }
            if (str_contains($log, self::LICENSE_SUCCESS_2020)) {
                $this->wasLicensed = true;
            }
        }
        return $this->wasLicensed;
    }
    
    public function __construct(UnityHub $hub, string $version) {
        $this->hub = $hub;
        $this->version = $version;
    }
    
    public function __toString(): string {
        return "Unity Editor v$this->version";
    }
    
    public function setExecutable(string $executable): void {
        assert(is_file($executable), "Failed to find Unity Editor executable at '$executable'!");
        $this->executable = $executable;
    }
    
    public function install(): bool {
        $this->hub->installEditor($this);
        return $this->isInstalled();
    }
    
    public function installModules(string ...$modules): bool {
        if (! $this->isInstalled()) {
            return false;
        }

        $modules = array_values(array_unique($modules));
        $missingModules = array_values(array_diff($modules, $this->getInstalledModules()));
        if ($missingModules === []) {
            return true;
        }
        
        try {
            $this->hub->installEditorModule($this, ...$missingModules);
            $installationError = null;
        } catch (ExecutionError $error) {
            $installationError = $error;
        }

        $missingModules = array_values(array_diff($modules, $this->getInstalledModules()));
        if ($missingModules !== []) {
            if ($installationError !== null) {
                throw $installationError;
            }
            throw ExecutionError::Error('AssertEditorModules', sprintf(
                'Unity Hub finished without installing the requested modules: %s.',
                implode(', ', $missingModules)
            ));
        }
        
        // Unity needs permission to access the installed files
        // https://stackoverflow.com/questions/61865817/jdk-directory-is-not-set-or-invalid-unity
        if ($this->executable !== null and FileSystem::commandExists('chmod')) {
            exec('chmod -R 777 ' . escapeshellarg(dirname($this->executable)));
        }
        
        return true;
    }

    /** @return list<string> */
    public function getInstalledModules(): array {
        $manifest = $this->findModuleManifest();
        if ($manifest === null) {
            return [];
        }

        $installedModules = [];
        foreach (JsonUtils::load($manifest) as $module) {
            if (is_array($module) and isset($module['id']) and ($module['selected'] ?? false) === true) {
                $installedModules[] = (string) $module['id'];
            }
        }
        return $installedModules;
    }

    private function findModuleManifest(): ?string {
        if ($this->executable === null) {
            return null;
        }

        $directory = dirname($this->executable);
        while (true) {
            $manifest = $directory . DIRECTORY_SEPARATOR . 'modules.json';
            if (is_file($manifest)) {
                return $manifest;
            }

            $parent = dirname($directory);
            if ($parent === $directory) {
                return null;
            }
            $directory = $parent;
        }
    }
    
    private const ARGUMENT_LICENSE_CREATE = '-createManualActivationFile';
    
    public const ARGUMENT_LICENSE_USE = '-manualLicenseFile';
    
    public function license(string $projectPath, bool $assumeSuccess = false): bool {
        foreach ($this->hub->findLicenses($this->version) as $licenseFile) {
            $result = $this->useLicenseFile($licenseFile);
            sleep(1);
            if ($result or $assumeSuccess or $this->isLicensed($projectPath)) {
                return true;
            }
        }
        
        return $this->tryToLicense();
    }
    
    private bool $hasTriedToLicense = false;
    
    private const LICENSE_IS_MISSING_2021 = 'Cancelling DisplayDialog: Failed to activate/update license';
    
    private const LICENSE_IS_MISSING_2022 = 'No valid Unity Editor license found. Please activate your license.';
    
    private const LICENSE_IS_MISSING_6000 = 'Unity has not been activated with a valid License.';
    
    private static function isLicenseMissing(string $stdout): bool {
        return str_contains($stdout, self::LICENSE_IS_MISSING_2021) or str_contains($stdout, self::LICENSE_IS_MISSING_2022) or str_contains($stdout, self::LICENSE_IS_MISSING_6000);
    }
    
    private function tryToLicense(): bool {
        if (! $this->hasTriedToLicense) {
            $this->hasTriedToLicense = true;
            
            if ($this->hub->activatePersonalLicenseThroughCLI()) {
                return true;
            }
            
            if ($file = $this->createLicenseFile()) {
                $this->hub->prepareLicense($file);
                
                if (UnityLicensor::hasCredentialsInEnvironment()) {
                    $licensor = new UnityLicensor();
                    $file = $licensor->sign($file);
                    $this->hub->prepareLicense($file);
                    return $this->useLicenseFile($file);
                }
            }
        }
        
        return false;
    }
    
    public function createLicenseFile(): ?string {
        $log = $this->execute(false, self::ARGUMENT_LICENSE_CREATE)->getOutput();
        $match = [];
        if (preg_match('~(Unity_v[^\s]+\.alf)~', $log, $match)) {
            $log = trim($match[1]);
            if (is_file($log)) {
                $file = temp_file(__CLASS__, 'ALF_');
                rename($log, $file);
                return realpath($file) ?: null;
            }
        }
        
        return null;
    }
    
    public function useLicenseFile(string $file): bool {
        $exitCode = $this->execute(false, self::ARGUMENT_LICENSE_USE, $file)->getExitCode();
        return $exitCode === 0 or $exitCode === 1;
    }
    
    private int $retryCount = 0;
    
    public function execute(bool $validateExitCode, string ...$arguments): Process {
        assert($this->isInstalled());
        if (getenv('UNITY_LEGACY_BEE_COMPAT') === '1') {
            LinuxBeeCompatibility::prepare($this->version, (string) $this->executable);
        }
        
        try {
            $process = $this->createProcess($arguments);
            UnityHub::runUnityProcess($process, $validateExitCode);
        } catch (ExecutionError $error) {
            if (self::isLicenseMissing($error->getStdOut()) and $this->tryToLicense()) {
                return $this->execute($validateExitCode, ...$arguments);
            }
            
            if ($error->getExitCode() === 199) {
                $this->retryCount ++;
                if ($this->retryCount < 3) {
                    return $this->execute($validateExitCode, ...$arguments);
                }
            }
            
            throw $error;
        }
        
        return $process;
    }
    
    private const EMPTY_MANIFEST = <<<EOT
{
  "dependencies": {
  }
}
  
EOT;
    
    private const EMPTY_PROJECT_SETTINGS = <<<EOT
%YAML 1.1
%TAG !u! tag:unity3d.com,2011:
--- !u!129 &1
PlayerSettings:
  productName: Empty Project

EOT;
    
    private const EMPTY_PROJECT_VERSION = <<<EOT
m_EditorVersion: %1\$s
m_EditorVersionWithRevision: %1\$s (%2\$s)

EOT;
    
    public function createEmptyProject(string $path, bool $useUnityAPI = true): UnityProject {
        if ($useUnityAPI) {
            $process = $this->execute(true, '-createProject', $path, '-quit');
        } else {
            $process = null;
            FileSystem::ensureDirectory($path);
            $resolvedPath = realpath($path);
            if ($resolvedPath === false) {
                throw ExecutionError::Error('AssertDirectory', "Failed to resolve project path '$path'!");
            }
            $path = $resolvedPath;
            FileSystem::ensureDirectory($path . DIRECTORY_SEPARATOR . 'Assets');
            FileSystem::ensureDirectory($path . DIRECTORY_SEPARATOR . 'Packages');
            FileSystem::ensureDirectory($path . DIRECTORY_SEPARATOR . 'ProjectSettings');
            
            file_put_contents($path . DIRECTORY_SEPARATOR . 'Packages' . DIRECTORY_SEPARATOR . 'manifest.json', self::EMPTY_MANIFEST);
            file_put_contents($path . DIRECTORY_SEPARATOR . 'ProjectSettings' . DIRECTORY_SEPARATOR . 'ProjectSettings.asset', self::EMPTY_PROJECT_SETTINGS);
            file_put_contents($path . DIRECTORY_SEPARATOR . 'ProjectSettings' . DIRECTORY_SEPARATOR . 'ProjectVersion.txt', sprintf(self::EMPTY_PROJECT_VERSION, $this->version, $this->hub->inventChangeset($this->version)));
        }
        
        $project = $this->hub->findProject($path, true);
        
        if (! $project) {
            throw ExecutionError::Error('AssertProject', "Failed to create empty project at '$path'!", $process);
        }
        
        return $project;
    }
    
    /** @param array<array-key, string> $arguments */
    private function createProcess(array $arguments): Process {
        $isLicenseRequest = (in_array(self::ARGUMENT_LICENSE_CREATE, $arguments) or in_array(self::ARGUMENT_LICENSE_USE, $arguments));
        
        if ($isLicenseRequest) {
            $arguments = array_merge([
                $this->executable,
                '-batchmode',
                '-logFile',
                '-'
            ], $arguments);
        } else {
            if ($endpoint = UnityEnvironment::getAcceleratorEndpoint()) {
                $params = UnityEnvironment::getAcceleratorParams();
                
                $arguments = array_merge([
                    '-EnableCacheServer',
                    '-cacheServerEndpoint',
                    $endpoint,
                    '-cacheServerEnableDownload',
                    'true',
                    '-cacheServerEnableUpload',
                    'true'
                ], $params, $arguments);
            }
            
            if (UnityEnvironment::getNoGraphics()) {
                $arguments = array_merge([
                    '-nographics'
                ], $arguments);
            } else {
                $arguments = array_merge([
                    '-logFile',
                    '-'
                ], $arguments);
            }
            
            $arguments = array_merge([
                $this->executable,
                '-batchmode',
                '-accept-apiupdate',
                '-timestamps'
            ], $arguments);
        }
        
        if (FileSystem::commandExists('xvfb-run')) {
            $arguments = array_merge([
                'xvfb-run',
                '-a'
            ], $arguments);
        }
        
        return new Process($arguments);
    }
}
