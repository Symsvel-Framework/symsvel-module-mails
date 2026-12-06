<?php

declare(strict_types=1);

namespace SymSvel\Module\Mails\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SharedMailEditorParityTest extends TestCase
{
    public function testBothAssembledScopesUseIdenticalRestrictedEditor(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['VisualMailEditor.svelte', 'visual-editor.ts'] as $name) {
            $bo = file_get_contents($root.'/bo/src/lib/modules/mails/'.$name);
            self::assertIsString($bo);
            self::assertSame($bo, file_get_contents($root.'/app/src/lib/modules/mails/'.$name));
        }
        self::assertSame(
            file_get_contents($root.'/bo/tests/visual-editor.svelte.test.ts'),
            file_get_contents($root.'/app/tests/visual-editor.svelte.test.ts'),
        );
    }
}
