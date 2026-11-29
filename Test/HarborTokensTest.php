<?php

use PHPUnit\Framework\TestCase;

class HarborTokensTest extends TestCase
{
    private const KIT_TOKENS = [
        'background', 'border', 'card', 'card-foreground', 'control-height',
        'foreground', 'input', 'input-surface', 'muted', 'muted-foreground',
        'primary', 'primary-foreground', 'radius', 'radius-md', 'radius-sm',
        'ring', 'space-1', 'space-2', 'space-3', 'space-4', 'space-6',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $kitFile = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($kitFile)) {
            $kitCss = self::stripComments(file_get_contents($kitFile));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~--'.$token.'\s*:~', $kitCss);
            }
        }

        $tokens = implode('|', self::KIT_TOKENS);
        $tokenFallback = '~\bvar\(\s*--(?:'.$tokens.')\s*,(?:[^()]++|(\((?:[^()]++|(?1))*\)))*\)~';
        foreach (['viewer.css', 'base.css'] as $file) {
            $css = self::stripComments(file_get_contents(__DIR__.'/../Assets/css/'.$file));
            $outsideVar = preg_replace($tokenFallback, 'var()', $css);
            $this->assertDoesNotMatchRegularExpression(
                '~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i',
                $outsideVar,
                $file
            );
        }
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $root = __DIR__.'/../Template';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression(
                    '~\sstyle\s*=\s*(?!"--[\w-]+:\s*<\?=)["\']~i',
                    file_get_contents($file->getPathname()),
                    $file->getPathname()
                );
            }
        }
    }

    private static function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
