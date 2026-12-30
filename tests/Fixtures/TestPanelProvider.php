<?php

declare(strict_types=1);

namespace Tapp\FilamentFormBuilder\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;
use Tapp\FilamentFormBuilder\FilamentFormBuilderPlugin;

class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugin(FilamentFormBuilderPlugin::make());
    }
}
