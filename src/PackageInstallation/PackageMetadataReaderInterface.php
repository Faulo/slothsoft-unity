<?php
declare(strict_types = 1);
namespace Slothsoft\Unity\PackageInstallation;

/** @internal */
interface PackageMetadataReaderInterface {
    public function read(string $packagePath): PackageMetadata;
}
