<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

return (new Configuration())
    ->addPathToScan(__DIR__ . '/bin/dump-container', isDev: false)
    ->addPathToScan(__DIR__ . '/bin/quality-notes', isDev: false)
    ->addPathToScan(__DIR__ . '/config/services.php', isDev: false)
    // Polyfilled by symfony/polyfill-mbstring when ext-mbstring is not installed.
    ->ignoreErrorsOnExtension('ext-mbstring', [ErrorType::SHADOW_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/polyfill-mbstring', [ErrorType::UNUSED_DEPENDENCY])
    // Used at runtime by Symfony PropertyInfo's PhpDocExtractor in QualitySerializer.
    ->ignoreErrorsOnPackage('phpdocumentor/reflection-docblock', [ErrorType::UNUSED_DEPENDENCY])
    // Used at runtime by Symfony Serializer's ObjectNormalizer in QualitySerializer.
    ->ignoreErrorsOnPackage('symfony/property-access', [ErrorType::UNUSED_DEPENDENCY])
    // Defined in ContainerConfigurator.php (loaded lazily by PhpFileLoader, not via Composer autoload.files).
    ->ignoreUnknownFunctions(['Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service']);
