<?php
declare(strict_types = 1);

namespace Slothsoft\Unity\DocFX;

use Slothsoft\Farah\FarahUrl\FarahUrl;
use Slothsoft\Farah\Module\Module;
use SplFileInfo;
use Spyc;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Creates DocFX configuration, templates, and table-of-contents files for Unity projects.
 *
 * @author Daniel Schulz
 * @since 2023-03-07
 * @internal
 */
final class Settings {
    
    const ASSET_TEMPLATES = 'farah://slothsoft@unity/docfx-templates';
    
    const DEFAULT_INDEX = <<<EOT
    # Documentation
    
    Add a README.md to your repository to change this page.
    EOT;
    
    const DEFAULT_FILTER = <<<EOT
    apiRules:
    - exclude:
          uidRegex: ^System\.Object
          type: Type
    - exclude:
          uidRegex: ^UnityEngine\.Object
          type: Type
    EOT;
    
    const FILE_INDEX = 'index.md';
    
    const FILE_README = 'README.md';
    
    const FILE_CHANGELOG = 'CHANGELOG.md';
    
    const FILE_LICENSE = 'LICENSE.md';
    
    const FILE_TOC = 'toc.yml';
    
    const FILE_DOCFX = 'docfx.json';
    
    const FILE_FILTER = 'filterConfig.yml';
    
    const DIR_API = 'api';
    
    const DIR_DOCS = 'docs';
    
    const DIR_TEMPLATE = 'templates' . DIRECTORY_SEPARATOR . 'unity';
    
    private Filesystem $fileSystem;
    
    private string $path;
    
    /** @var array<string, mixed> */
    private array $config = [
        'version' => 1,
        'isRoot' => true,
        'tools' => [
            'docfx' => [
                'version' => '2.62.1',
                'commands' => [
                    'docfx'
                ]
            ]
        ]
    ];
    
    /** @var array<string, mixed> */
    private array $data = [
        'metadata' => [],
        'build' => [
            'globalMetadata' => [
                '_enableSearch' => true,
                '_enableNewTab' => true,
                '_disableContribution' => true
            ],
            'content' => [
                [
                    'src' => '.',
                    'files' => [
                        '*.yml',
                        '*.md'
                    ],
                    'dest' => '.'
                ],
                [
                    'src' => self::DIR_API,
                    'files' => '*',
                    'dest' => self::DIR_API
                ]
            ],
            'xref' => [
                'https://normanderwan.github.io/UnityXrefMaps/xrefmap.yml'
            ],
            'xrefService' => [
                'https://learn.microsoft.com/api/xref/query?uid={uid}'
            ],
            'dest' => 'html'
        ]
    ];
    
    /** @var array<string, string> */
    private array $toc = [
        self::DIR_API . '/' => 'API'
    ];
    
    private ?\SplFileInfo $docs = null;
    
    private ?\SplFileInfo $readme = null;
    
    private ?\SplFileInfo $changelog = null;
    
    private ?\SplFileInfo $license = null;
    
    /** @var list<\SplFileInfo> */
    private array $markdowns = [];
    
    /** @var array<string, null> */
    private array $projects = [];
    
    public function __construct(string $path) {
        $this->fileSystem = new Filesystem();
        $resolvedPath = realpath($path);
        if ($resolvedPath === false) {
            throw new \InvalidArgumentException("Unable to resolve documentation source '$path'.");
        }
        $this->path = $resolvedPath;
        
        $plugins = realpath($this->path . DIRECTORY_SEPARATOR . 'Assets' . DIRECTORY_SEPARATOR . 'Plugins');
        if ($plugins) {
            $this->addDirectory('Assets', function (SplFileInfo $file) use ($plugins): bool {
                $path = $file->getRealPath();
                return $path !== false && ! str_contains($path, $plugins);
            });
        } else {
            $this->addDirectory('Assets');
        }
        
        $this->addDirectory('Packages');
        
        $this->addRootDirectory();
        
        if ($this->docs) {
            $this->toc[self::DIR_DOCS . '/'] = 'Docs';
            $this->addManual();
        }
        
        foreach ($this->markdowns as $file) {
            switch ($file->getFilename()) {
                case self::FILE_README:
                    $this->readme = $file;
                    break;
                case self::FILE_CHANGELOG:
                    $this->changelog = $file;
                    break;
                case self::FILE_LICENSE:
                    $this->license = $file;
                    break;
            }
        }
        
        if ($this->changelog) {
            $this->toc[self::FILE_CHANGELOG] = 'Changelog';
        }
        
        if ($this->license) {
            $this->toc[self::FILE_LICENSE] = 'License';
        }
        
        $this->data['metadata'][] = [
            'filter' => 'filterConfig.yml',
            'src' => [
                [
                    'src' => '..',
                    'files' => array_keys($this->projects)
                ]
            ],
            'dest' => self::DIR_API
        ];
    }
    
    public function setTemplate(string $template): void {
        if ($template === 'default') {
            unset($this->data['build']['template']);
        } else {
            $this->data['build']['template'] = [
                'default',
                "templates/$template"
            ];
        }
    }
    
    private function addDirectory(string $directory, ?callable $include = null): void {
        $directory = new \RecursiveDirectoryIterator($this->path . DIRECTORY_SEPARATOR . $directory);
        $iterator = new \RecursiveIteratorIterator($directory, \RecursiveIteratorIterator::SELF_FIRST);
        
        foreach ($iterator as $file) {
            if ($include !== null and ! $include($file)) {
                continue;
            }
            $this->processFile($file);
        }
    }
    
    private function addRootDirectory(): void {
        $directory = new \DirectoryIterator($this->path);
        foreach ($directory as $file) {
            if ($file->isDot()) {
                continue;
            }
            $path = $file->getRealPath();
            if ($path !== false) {
                $this->processFile(new SplFileInfo($path));
            }
        }
    }
    
    private function processFile(\SplFileInfo $file): void {
        if ($file->isFile()) {
            switch ($file->getExtension()) {
                case 'asmdef':
                    $this->projects[$file->getBasename('.asmdef') . '.csproj'] = null;
                    break;
                case 'md':
                    $this->markdowns[] = $file;
                    break;
            }
        }
        if ($file->isDir()) {
            switch ($file->getFilename()) {
                case 'Documentation~':
                case 'Documentation':
                    $this->docs = $file;
                    break;
            }
        }
    }
    
    private function addManual(): void {
        $this->data['build']['content'][] = [
            'src' => 'docs',
            'files' => [
                '**/*.yml',
                '**/*.md'
            ],
            'dest' => 'docs'
        ];
        $this->data['build']['resource'] = [
            [
                'src' => 'docs',
                'files' => [
                    '**/*.png',
                    '**/*.jpg',
                    '**/*.svg',
                    '**/*.webp'
                ],
                'dest' => 'docs'
            ]
        ];
    }
    
    public function export(?string $target = null): string {
        if ($target === null) {
            $target = $this->path . DIRECTORY_SEPARATOR . '.Documentation';
        }
        
        $this->ensureDirectory($target);
        
        $templatesDirectory = Module::resolveToAsset(FarahUrl::createFromReference(self::ASSET_TEMPLATES))->getManifestElement()->getAttribute('realpath');
        $this->fileSystem->mirror($templatesDirectory, $target . DIRECTORY_SEPARATOR . 'templates');
        
        file_put_contents($target . DIRECTORY_SEPARATOR . self::FILE_DOCFX, $this->encode($this->data));
        if ($this->readme) {
            copy($this->readme->getRealpath(), $target . DIRECTORY_SEPARATOR . self::FILE_INDEX);
        } else {
            file_put_contents($target . DIRECTORY_SEPARATOR . self::FILE_INDEX, self::DEFAULT_INDEX);
        }
        if ($this->changelog) {
            copy($this->changelog->getRealpath(), $target . DIRECTORY_SEPARATOR . self::FILE_CHANGELOG);
        }
        if ($this->license) {
            copy($this->license->getRealpath(), $target . DIRECTORY_SEPARATOR . self::FILE_LICENSE);
        }
        file_put_contents($target . DIRECTORY_SEPARATOR . self::FILE_TOC, $this->encodeToC($this->toc));
        
        file_put_contents($target . DIRECTORY_SEPARATOR . self::FILE_FILTER, self::DEFAULT_FILTER);
        
        $configDir = $target . DIRECTORY_SEPARATOR . '.config';
        $this->ensureDirectory($configDir);
        file_put_contents($configDir . DIRECTORY_SEPARATOR . 'dotnet-tools.json', $this->encode($this->config));
        
        $docsDir = $target . DIRECTORY_SEPARATOR . self::DIR_DOCS;
        if ($this->docs) {
            $this->fileSystem->mirror($this->docs->getRealPath(), $docsDir);
            $hasOwnToC = file_exists($docsDir . DIRECTORY_SEPARATOR . self::FILE_TOC);
            if (! $hasOwnToC and $toc = $this->createToc($this->docs)) {
                file_put_contents($docsDir . DIRECTORY_SEPARATOR . self::FILE_TOC, $this->encodeToC($toc));
            }
        }
        
        $resolvedTarget = realpath($target);
        if ($resolvedTarget === false) {
            throw new \RuntimeException("Unable to resolve documentation output '$target'.");
        }
        return $resolvedTarget;
    }
    
    private function ensureDirectory(string $directory): void {
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
    }
    
    /** @param array<array-key, mixed> $data */
    private function encode(array $data): string {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }
    
    /** @param array<string, string> $toc */
    private function encodeToC(array $toc): string {
        $yaml = [];
        foreach ($toc as $key => $val) {
            $yaml[] = [
                'name' => $val,
                'href' => $key
            ];
        }
        return Spyc::YAMLDump($yaml);
    }
    
    /** @return array<string, string> */
    private function createToC(\SplFileInfo $dir): array {
        $toc = [];
        $directory = new \DirectoryIterator($dir->getRealPath());
        foreach ($directory as $file) {
            if ($file->isFile()) {
                $ext = $file->getExtension();
                switch ($ext) {
                    case 'yml':
                    case 'md':
                        $toc[$file->getFilename()] = $file->getBasename(".$ext");
                        break;
                }
            }
        }
        asort($toc);
        return $toc;
    }
    
    public function __toString(): string {
        return $this->encode($this->data);
    }
}
