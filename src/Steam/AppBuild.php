<?php
declare(strict_types = 1);

namespace Slothsoft\Unity\Steam;

use Mintopia\VDFKeyValue\Encoder;
use RuntimeException;

/**
 * Builds Steam app build VDF files for SteamCMD uploads.
 *
 * @author Daniel Schulz
 * @since 2022-08-05
 * @internal
 */
final class AppBuild {
    
    /** @var array<string, mixed> */
    private array $data = [
        "Depots" => []
    ];
    
    /**
     * Creates an app build with the Steam app ID, description, content root, and build output path.
     *
     * @param string $description Internal description for the build.
     * @param string $contentPath Content root, relative to the generated VDF file when given as a relative path.
     * @param string $buildPath Directory for build logs and cache files.
     */
    public function __construct(string $appId, string $description, string $contentPath, string $buildPath) {
        $this->fixEncoding($appId);
        $this->fixEncoding($description);
        $this->fixEncoding($contentPath);
        $this->fixEncoding($buildPath);
        
        $this->data['AppID'] = $appId;
        $this->data['Desc'] = $description;
        $this->data['ContentRoot'] = $contentPath;
        $this->data['BuildOutput'] = $buildPath;
    }
    
    /**
     * Adds a depot file mapping to this app build.
     *
     * @param string $localPath File pattern relative to the content root.
     * @param string $depotPath Destination relative to the depot root.
     * @param string $recursive Use '1' to include subfolders or '0' to exclude them.
     */
    public function addDepot(string $depotId, string $localPath = '*', string $depotPath = '.', string $recursive = '1'): void {
        $this->fixEncoding($depotId);
        $this->fixEncoding($localPath);
        $this->fixEncoding($depotPath);
        $this->fixEncoding($recursive);
        
        $this->data['Depots'][$depotId] = [
            "FileMapping" => [
                "LocalPath" => $localPath,
                "DepotPath" => $depotPath,
                "recursive" => $recursive
            ]
        ];
    }
    
    /**
     * Marks the uploaded build live on the given Steam branch.
     */
    public function setLive(string $branch): void {
        $this->fixEncoding($branch);
        
        $this->data['SetLive'] = $branch;
    }
    
    const SUPPORTED_ENCODINGS = [
        'UTF-8',
        'Windows-1252',
        'ISO-8859-1'
    ];
    
    private function fixEncoding(string &$value): void {
        $encoding = mb_detect_encoding($value, self::SUPPORTED_ENCODINGS);
        if ($encoding and $encoding !== 'UTF-8') {
            $converted = mb_convert_encoding($value, 'UTF-8', $encoding);
            if ($converted === false) {
                throw new RuntimeException('Unable to convert Steam build value to UTF-8.');
            }
            $value = $converted;
        }
    }
    
    public function __toString(): string {
        $encoder = new Encoder();
        return $encoder->encode('AppBuild', $this->data);
    }
}
