<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\EditarPerfil;
use App\Filament\Widgets\EncomendasDaSemana;
use App\Filament\Widgets\FaturamentoDiario;
use App\Filament\Widgets\ResumoDoMes;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            /*
             * Navegação client-side, via wire:navigate.
             *
             * Sem isso cada clique no menu recarrega a página inteira e o
             * Laravel sobe do zero — numa lambda isso custa caro. Com o SPA
             * ligado só o conteúdo é trocado, e o prefetching adianta o
             * carregamento assim que o mouse passa pelo link.
             */
            ->spa(hasPrefetching: true)
            // sem isso não existe tela de trocar a senha em lugar nenhum
            ->profile(EditarPerfil::class, isSimple: false)
            ->brandName('Duetto Doces')
            // URL relativa de propósito: o panel() roda no register(), antes do
            // boot() onde o forceScheme('https') é aplicado, então um asset()
            // aqui monta link http e o navegador bloqueia por mixed content
            ->favicon('/favicon.ico')
            // marrom de brownie no primário, âmbar no destaque
            ->colors([
                'primary' => Color::Amber,
                'danger' => Color::Rose,
                'success' => Color::Emerald,
                'warning' => Color::Orange,
            ])
            // conserta o cabeçalho de tabela empilhada no celular (ver a view)
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.pwa'))
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_START, fn () => view('filament.logo-login'), scopes: \Filament\Auth\Pages\Login::class)
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => view('filament.correcoes-tabela'))
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => view('filament.tema'))
            ->maxContentWidth(Width::Full)
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups([
                NavigationGroup::make('Estoque')
                    ->icon('heroicon-o-cube'),
                NavigationGroup::make('Operação')
                    ->icon('heroicon-o-fire'),
                NavigationGroup::make('Financeiro')
                    ->icon('heroicon-o-banknotes'),
                NavigationGroup::make('Cadastros')
                    ->icon('heroicon-o-users')
                    ->collapsed(),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // sem AccountWidget nem FilamentInfoWidget: ocupam espaço e não dizem nada.
            // ordem: números do mês, o que precisa sair do forno, e o gráfico por último
            ->widgets([
                ResumoDoMes::class,
                EncomendasDaSemana::class,
                FaturamentoDiario::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
