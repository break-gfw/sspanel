<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

$finder = Finder::create()
    ->in(__DIR__)
    ->exclude(['vendor', 'storage', 'coverage'])
    ->name('*.php');

return (new Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PSR12' => true,
        'array_syntax' => ['syntax' => 'short'],
        'blank_line_between_import_groups' => false,
        'no_blank_lines_after_class_opening' => true,
        'class_definition' => [
            'inline_constructor_arguments' => true,
            'space_before_parenthesis' => false,
        ],
    ])
    ->setFinder($finder);
