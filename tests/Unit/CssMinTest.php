<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CssMinTest extends TestCase
{
    public function testCssVariables()
    {
        // Native CSS custom properties are preserved.
        $this->assertSame(
            ':root{--sidebar-width:360px}.sidebar{width:var(--sidebar-width)}',
            \CssMin::minify(':root { --sidebar-width: 360px; } .sidebar { width: var(--sidebar-width); }')
        );

        // ... also inside clamp().
        $this->assertSame(
            '.sidebar{width:clamp(280px, 25vw, var(--sidebar-width))}',
            \CssMin::minify('.sidebar { width: clamp(280px, 25vw, var(--sidebar-width)); }')
        );

        // Legacy CssMin variables are still resolved.
        $this->assertSame(
            '.sidebar{width:360px}',
            \CssMin::minify('@variables { sidebarWidth: 360px; } .sidebar { width: var(sidebarWidth); }')
        );
    }
}
