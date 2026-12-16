<?php

use App\Filament\Resources\Receitas\Pages\EditReceita;
use App\Filament\Resources\Receitas\Pages\ListReceitas;
use App\Models\Insumo;
use App\Models\Produto;
use App\Models\Receita;
use App\Models\User;
use App\Services\ExecutarProducao;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

/*
 * Mesma massa de cookie em 30, 40 e 60 g. A ficha rende 20 cookies de 60 g
 * (1.200 g de massa) e custa R$ 30: R$ 0,025 por grama de massa.
 */

beforeEach(fn () => actingAs(User::factory()->create()));

function fichaDeCookie(): array
{
    $massa = Insumo::create([
        'nome' => 'Massa base', 'unidade_base' => 'g',
        'estoque_atual' => '5000', 'custo_medio' => '0.0500', 'estoque_minimo' => '0',
    ]);
    $nutella = Insumo::create([
        'nome' => 'Nutella', 'unidade_base' => 'g',
        'estoque_atual' => '1000', 'custo_medio' => '0.1000', 'estoque_minimo' => '0',
    ]);

    $cookie60 = Produto::create(['nome' => 'Cookie 60g', 'preco_venda' => '9.00']);
    $cookie30 = Produto::create(['nome' => 'Cookie 30g', 'preco_venda' => '5.00']);
    $cookie40 = Produto::create(['nome' => 'Cookie 40g', 'preco_venda' => '6.50']);
    $nutella30 = Produto::create(['nome' => 'Cookie Nutella 30g', 'preco_venda' => '6.00']);

    $receita = Receita::create(['produto_id' => $cookie60->id, 'rendimento' => '20', 'peso_unidade' => '60']);
    $receita->itens()->create(['insumo_id' => $massa->id, 'quantidade' => '600']); // R$ 30

    $t30 = $receita->tamanhos()->create(['produto_id' => $cookie30->id, 'peso' => '30']);
    $t40 = $receita->tamanhos()->create(['produto_id' => $cookie40->id, 'peso' => '40']);
    $tNutella = $receita->tamanhos()->create([
        'produto_id' => $nutella30->id, 'peso' => '30', 'insumo_id' => $nutella->id, 'quantidade_recheio' => '5',
    ]);

    return compact('massa', 'nutella', 'cookie60', 'cookie30', 'cookie40', 'nutella30', 'receita', 't30', 't40', 'tNutella');
}

it('divide a massa pelo peso e soma o recheio do tamanho', function () {
    $f = fichaDeCookie();

    // 10 de 30 g + 10 de 30 g com Nutella = 600 g; sobram 600 g = 10 de 60 g
    $producao = app(ExecutarProducao::class)->executar($f['receita'], '1', tamanhos: [
        $f['t30']->id => '10',
        $f['tNutella']->id => '10',
    ]);

    expect((string) $producao->quantidade_produzida)->toBe('30.000')
        ->and((string) $producao->custo_total)->toBe('35.00')
        ->and((string) $f['cookie30']->refresh()->estoque_atual)->toBe('10.000')
        ->and((string) $f['cookie30']->custo_unitario)->toBe('0.7500')
        ->and((string) $f['nutella30']->refresh()->custo_unitario)->toBe('1.2500')
        ->and((string) $f['cookie60']->refresh()->estoque_atual)->toBe('10.000')
        ->and((string) $f['cookie60']->custo_unitario)->toBe('1.5000')
        ->and((string) $f['nutella']->refresh()->estoque_atual)->toBe('950.000')
        ->and((string) $f['massa']->refresh()->estoque_atual)->toBe('4400.000');
});

it('sobra vira cookie inteiro da ficha e o farelo entra no custo do que saiu', function () {
    $f = fichaDeCookie();

    // 5 de 40 g = 200 g; sobram 1.000 g = 16 de 60 g (960 g) e 40 g de farelo
    $producao = app(ExecutarProducao::class)->executar($f['receita'], '1', tamanhos: [$f['t40']->id => '5']);

    $custoLotes = $producao->movimentacoes()->deProdutos()->get()
        ->sum(fn ($m) => (float) $m->quantidade * (float) $m->custo_unitario);

    expect((string) $f['cookie40']->refresh()->estoque_atual)->toBe('5.000')
        ->and((string) $f['cookie60']->refresh()->estoque_atual)->toBe('16.000')
        ->and((string) $producao->quantidade_produzida)->toBe('21.000')
        // a massa inteira (R$ 30) fica nos cookies; peso a peso, 40 g custa 2/3 de 60 g
        ->and(round($custoLotes, 2))->toBe(30.0)
        ->and(round((float) $f['cookie40']->custo_unitario / (float) $f['cookie60']->custo_unitario, 3))->toBe(0.667);
});

it('recusa quando os tamanhos pedem mais massa que a fornada', function () {
    $f = fichaDeCookie();

    expect(fn () => app(ExecutarProducao::class)->executar($f['receita'], '1', tamanhos: [$f['t40']->id => '31']))
        ->toThrow(InvalidArgumentException::class, '1.200 g');

    expect($f['receita']->producoes()->count())->toBe(0)
        ->and((string) $f['massa']->refresh()->estoque_atual)->toBe('5000.000');
});

it('pede o peso da unidade na ficha para usar tamanhos', function () {
    $f = fichaDeCookie();
    $f['receita']->update(['peso_unidade' => null]);

    expect(fn () => app(ExecutarProducao::class)->executar($f['receita'], '1', tamanhos: [$f['t30']->id => '2']))
        ->toThrow(InvalidArgumentException::class, 'peso de cada unidade');
});

it('ficha com tamanhos cadastrados produz como antes se nenhum for escolhido', function () {
    $f = fichaDeCookie();

    app(ExecutarProducao::class)->executar($f['receita'], '0.5');

    expect((string) $f['cookie60']->refresh()->estoque_atual)->toBe('10.000')
        ->and((string) $f['cookie60']->custo_unitario)->toBe('1.5000');
});

it('produz pela tela e o estorno desfaz tudo', function () {
    $f = fichaDeCookie();

    Livewire::test(ListReceitas::class)
        ->callAction(TestAction::make('produzir')->table($f['receita']), [
            'multiplicador' => '2',
            'tamanhos' => [$f['t30']->id => '40', $f['tNutella']->id => '4'],
        ])
        ->assertHasNoFormErrors()
        ->assertNotified('Produção registrada');

    // 2 fornadas = 2.400 g; 44 de 30 g = 1.320 g; sobram 1.080 g = 18 de 60 g
    expect((string) $f['cookie30']->refresh()->estoque_atual)->toBe('40.000')
        ->and((string) $f['nutella30']->refresh()->estoque_atual)->toBe('4.000')
        ->and((string) $f['cookie60']->refresh()->estoque_atual)->toBe('18.000');

    app(ExecutarProducao::class)->estornar($f['receita']->producoes()->sole());

    expect((string) $f['cookie30']->refresh()->estoque_atual)->toBe('0.000')
        ->and((string) $f['cookie60']->refresh()->estoque_atual)->toBe('0.000')
        ->and((string) $f['massa']->refresh()->estoque_atual)->toBe('5000.000')
        ->and((string) $f['nutella']->refresh()->estoque_atual)->toBe('1000.000');
});

it('cadastra tamanho com recheio na ficha e exige o peso da unidade', function () {
    $f = fichaDeCookie();
    $f['receita']->tamanhos()->delete();
    $f['receita']->update(['peso_unidade' => null]);

    $novo = ['novo' => [
        'produto_id' => $f['nutella30']->id, 'peso' => '30',
        'insumo_id' => $f['nutella']->id, 'quantidade_recheio' => '5',
    ]];

    Livewire::test(EditReceita::class, ['record' => $f['receita']->getRouteKey()])
        ->set('data.tamanhos', $novo)
        ->call('save')
        ->assertHasFormErrors(['peso_unidade']);

    Livewire::test(EditReceita::class, ['record' => $f['receita']->getRouteKey()])
        ->set('data.peso_unidade', '60')
        ->set('data.tamanhos', $novo)
        ->call('save')
        ->assertHasNoFormErrors();

    $tamanho = $f['receita']->tamanhos()->sole();

    expect((string) $tamanho->peso)->toBe('30.000')
        ->and((string) $tamanho->quantidade_recheio)->toBe('5.000')
        ->and((string) $f['receita']->refresh()->peso_unidade)->toBe('60.000');
});
