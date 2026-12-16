<?php

namespace App\Services;

use App\Enums\TipoMovimentacao;
use App\Models\Insumo;
use App\Models\Producao;
use App\Models\Produto;
use App\Models\Receita;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Transforma insumo em produto acabado usando a ficha técnica.
 *
 * É aqui que o custo do brownie aparece. Ele nunca é digitado: sai da soma
 * dos insumos baixados, pelo custo médio do momento da fornada.
 *
 * Parte da fornada pode sair como outro produto:
 *  - recheio (ex.: 7 com Nutella): mesma fatia de massa + o recheio;
 *  - outro tamanho (ex.: cookie de 30 g): fatia de massa proporcional ao peso,
 *    com recheio próprio se a ficha disser.
 *
 * O custo da massa é dividido pelo peso de massa de cada unidade produzida.
 * Sem tamanhos, todas pesam igual e isso é o mesmo que dividir por unidade.
 */
class ExecutarProducao
{
    /**
     * @param  string  $multiplicador  0.5 = meia fornada, 3 = três fornadas.
     * @param  array<int, string|null>  $recheios  [receita_recheio_id => unidades recheadas].
     * @param  array<int, string|null>  $tamanhos  [receita_tamanho_id => unidades desse tamanho].
     *                                             O resto da massa sai no produto da ficha.
     */
    public function executar(
        Receita $receita,
        string $multiplicador = '1',
        ?string $data = null,
        ?string $observacoes = null,
        array $recheios = [],
        array $tamanhos = [],
    ): Producao {
        $multiplicador = $this->validarMultiplicador($multiplicador);
        $recheios = $this->normalizarUnidades($recheios, 'A quantidade recheada não pode ser negativa.');
        $tamanhos = $this->normalizarUnidades($tamanhos, 'A quantidade de cada tamanho não pode ser negativa.');

        return DB::transaction(function () use ($receita, $multiplicador, $data, $observacoes, $recheios, $tamanhos) {
            $receita = Receita::query()
                ->with(['itens', 'recheios', 'tamanhos', 'produto'])
                ->lockForUpdate()
                ->findOrFail($receita->id);

            // trava todo insumo envolvido antes de ler o custo médio
            $ids = $receita->itens->pluck('insumo_id')
                ->merge($receita->recheios->pluck('insumo_id'))
                ->merge($receita->tamanhos->pluck('insumo_id'))
                ->filter()->unique()->values();

            $insumos = Insumo::query()->whereKey($ids)->lockForUpdate()->get()->keyBy('id');

            $plano = $this->planejar($receita, $multiplicador, $recheios, $tamanhos, $insumos);

            // 1. baixa os insumos (estoque negativo é permitido de propósito:
            //    eles usam a farinha antes de lançar a compra)
            foreach ($plano['consumos'] as $consumo) {
                $insumo = $consumo['insumo'];
                $insumo->forceFill([
                    'estoque_atual' => Decimal::quantidade(Decimal::sub($insumo->estoque_atual, $consumo['quantidade'])),
                ])->save();
            }

            // 2. registra a produção
            $producao = Producao::create([
                'receita_id' => $receita->id,
                'data' => $data ?? now()->toDateString(),
                'multiplicador' => $multiplicador,
                'quantidade_produzida' => $plano['quantidade_produzida'],
                'custo_total' => $plano['custo_total'],
                'observacoes' => $observacoes,
            ]);

            $nomeProduto = $receita->produto?->nome;

            // 3. movimentações de saída dos insumos
            foreach ($plano['consumos'] as $consumo) {
                $consumo['insumo']->movimentacoes()->create([
                    'tipo' => TipoMovimentacao::Saida,
                    'quantidade' => $consumo['quantidade'],
                    'custo_unitario' => Decimal::custo($consumo['insumo']->custo_medio),
                    'observacao' => 'Produção de '.$nomeProduto,
                    'origem_id' => $producao->id,
                    'origem_type' => Producao::class,
                ]);
            }

            // 4. entra cada lote no seu produto, misturando com o estoque anterior
            foreach ($plano['lotes'] as $lote) {
                $produto = Produto::query()->lockForUpdate()->findOrFail($lote['produto_id']);

                $this->misturarLoteNoProduto($produto, $lote['quantidade'], $lote['custo']);

                $produto->movimentacoes()->create([
                    'tipo' => TipoMovimentacao::Entrada,
                    'quantidade' => $lote['quantidade'],
                    'custo_unitario' => Decimal::custo(Decimal::div($lote['custo'], $lote['quantidade'])),
                    'observacao' => 'Fornada '.$multiplicador.'x de '.$receita->nome_exibicao,
                    'origem_id' => $producao->id,
                    'origem_type' => Producao::class,
                ]);
            }

            return $producao;
        });
    }

    /**
     * O que a fornada vai consumir e render, com os custos médios de agora.
     * Para a prévia na tela; não grava nada. Valores chegam como o serviço
     * recebe (sem máscara).
     *
     * @return array{
     *     consumos: list<array{insumo: Insumo, quantidade: string, custo: string}>,
     *     lotes: list<array{produto_id: int, nome: string, quantidade: string, custo: string}>,
     *     quantidade_produzida: string, custo_total: string,
     *     massa_total: string|null, massa_usada: string|null
     * }
     */
    public function simular(Receita $receita, string $multiplicador = '1', array $recheios = [], array $tamanhos = [], bool $validarMassa = true): array
    {
        $multiplicador = $this->validarMultiplicador($multiplicador);
        $recheios = $this->normalizarUnidades($recheios, 'A quantidade recheada não pode ser negativa.');
        $tamanhos = $this->normalizarUnidades($tamanhos, 'A quantidade de cada tamanho não pode ser negativa.');

        $receita->loadMissing(['itens.insumo', 'recheios.insumo', 'recheios.produto', 'tamanhos.insumo', 'tamanhos.produto', 'produto']);

        $insumos = $receita->itens->pluck('insumo')
            ->merge($receita->recheios->pluck('insumo'))
            ->merge($receita->tamanhos->pluck('insumo'))
            ->filter()->keyBy('id');

        return $this->planejar($receita, $multiplicador, $recheios, $tamanhos, $insumos, $validarMassa);
    }

    /**
     * Monta a fornada sem gravar: consumos de insumo e lotes de produto com custo.
     *
     * Conta tudo em peso de massa. Recheio da ficha pesa como a unidade padrão.
     * Sem tamanhos, cada unidade "pesa 1" e a sobra pode ser fracionada
     * (meia fornada de 15 = 7,5), como sempre foi. Com tamanhos, a sobra vira
     * unidades inteiras do produto da ficha e o farelo de massa que não fecha
     * uma unidade é absorvido no custo do que saiu.
     *
     * @param  Collection<int, Insumo>  $insumos  por id
     */
    private function planejar(Receita $receita, string $multiplicador, array $recheios, array $tamanhos, Collection $insumos, bool $validarMassa = true): array
    {
        $fornada = Decimal::quantidade(Decimal::mul($receita->rendimento, $multiplicador));

        $variacoesRecheio = $receita->recheios->whereIn('id', array_keys($recheios));
        $variacoesTamanho = $receita->tamanhos->whereIn('id', array_keys($tamanhos));

        if ($variacoesRecheio->count() !== count($recheios)) {
            throw new InvalidArgumentException('Recheio não pertence a esta ficha.');
        }

        if ($variacoesTamanho->count() !== count($tamanhos)) {
            throw new InvalidArgumentException('Tamanho não pertence a esta ficha.');
        }

        $usaTamanhos = $tamanhos !== [];
        $pesoPadrao = '1';

        if ($usaTamanhos) {
            if (! $receita->peso_unidade || ! Decimal::positivo($receita->peso_unidade)) {
                throw new InvalidArgumentException(
                    'Informe na ficha o peso de cada unidade para produzir em outros tamanhos.'
                );
            }

            $pesoPadrao = (string) $receita->peso_unidade;
        }

        $massaTotal = Decimal::mul($fornada, $pesoPadrao);
        $massaUsada = '0';

        foreach ($variacoesRecheio as $v) {
            $massaUsada = Decimal::soma($massaUsada, Decimal::mul($recheios[$v->id], $pesoPadrao));
        }

        foreach ($variacoesTamanho as $v) {
            $massaUsada = Decimal::soma($massaUsada, Decimal::mul($tamanhos[$v->id], $v->peso));
        }

        if ($validarMassa && Decimal::maior($massaUsada, $massaTotal)) {
            throw new InvalidArgumentException($usaTamanhos
                ? 'A fornada tem '.Decimal::paraBrEnxuto($massaTotal).' g de massa; as quantidades pedem '
                    .Decimal::paraBrEnxuto($massaUsada).' g.'
                : 'A fornada rende '.Decimal::paraBrEnxuto($fornada)
                    .' unidades; não dá para rechear '.Decimal::paraBrEnxuto($massaUsada).'.'
            );
        }

        $sobra = Decimal::div(Decimal::sub($massaTotal, $massaUsada), $pesoPadrao);

        if (Decimal::negativo($sobra)) {
            $sobra = '0'; // só acontece sem validar, no aviso de estoque
        }

        if ($usaTamanhos) {
            $sobra = bcadd($sobra, '0', 0); // só unidade inteira; bcmath trunca
        }

        // 1. massa
        $consumos = [];
        $custoMassa = '0';

        foreach ($receita->itens as $item) {
            $consumo = $this->consumo($insumos, $item->insumo_id, Decimal::mul($item->quantidade, $multiplicador));
            $consumos[] = $consumo;
            $custoMassa = Decimal::soma($custoMassa, $consumo['custo']);
        }

        $custoMassa = Decimal::dinheiro($custoMassa);

        // 2. lotes: [produto, unidades, peso de massa por unidade, custo do recheio]
        $lotes = [];

        foreach ($variacoesRecheio as $v) {
            $unidades = $recheios[$v->id];
            $consumo = $this->consumo($insumos, $v->insumo_id, Decimal::mul($v->quantidade, $unidades));
            $consumos[] = $consumo;
            $lotes[] = [$v->produto_id, $v->produto?->nome, $unidades, $pesoPadrao, $consumo['custo']];
        }

        foreach ($variacoesTamanho as $v) {
            $unidades = $tamanhos[$v->id];
            $custoRecheio = '0';

            if ($v->temRecheio()) {
                $consumo = $this->consumo($insumos, $v->insumo_id, Decimal::mul($v->quantidade_recheio, $unidades));
                $consumos[] = $consumo;
                $custoRecheio = $consumo['custo'];
            }

            $lotes[] = [$v->produto_id, $v->produto?->nome, $unidades, (string) $v->peso, $custoRecheio];
        }

        if (Decimal::positivo($sobra)) {
            $lotes[] = [$receita->produto_id, $receita->produto?->nome, Decimal::quantidade($sobra), $pesoPadrao, '0'];
        }

        // 3. divide a massa pelo peso; o último lote leva o resto e a soma fecha
        $massaProduzida = '0';

        foreach ($lotes as [, , $unidades, $peso]) {
            $massaProduzida = Decimal::soma($massaProduzida, Decimal::mul($unidades, $peso));
        }

        $resultado = [];
        $massaRestante = $custoMassa;
        $custoTotal = $custoMassa;
        $ultimo = array_key_last($lotes);

        foreach ($lotes as $i => [$produtoId, $nome, $unidades, $peso, $custoRecheio]) {
            $parteMassa = $i === $ultimo
                ? $massaRestante
                : Decimal::div(Decimal::mul($custoMassa, Decimal::mul($unidades, $peso)), $massaProduzida);

            $massaRestante = Decimal::sub($massaRestante, $parteMassa);
            $custoTotal = Decimal::soma($custoTotal, $custoRecheio);

            $resultado[] = [
                'produto_id' => $produtoId,
                'nome' => (string) $nome,
                'quantidade' => Decimal::quantidade($unidades),
                'custo' => Decimal::soma($parteMassa, $custoRecheio),
            ];
        }

        return [
            'consumos' => $consumos,
            'lotes' => $resultado,
            'quantidade_produzida' => Decimal::quantidade(Decimal::somaLista(array_column($resultado, 'quantidade'))),
            'custo_total' => Decimal::dinheiro($custoTotal),
            'massa_total' => $usaTamanhos ? Decimal::quantidade($massaTotal) : null,
            'massa_usada' => $usaTamanhos ? Decimal::quantidade(Decimal::sub($massaTotal, Decimal::mul($sobra, $pesoPadrao))) : null,
        ];
    }

    /** @return array{insumo: Insumo, quantidade: string, custo: string} */
    private function consumo(Collection $insumos, int $insumoId, string $quantidade): array
    {
        $insumo = $insumos->get($insumoId) ?? Insumo::query()->findOrFail($insumoId);
        $quantidade = Decimal::quantidade($quantidade);

        return [
            'insumo' => $insumo,
            'quantidade' => $quantidade,
            'custo' => Decimal::mul($quantidade, $insumo->custo_medio),
        ];
    }

    private function validarMultiplicador(string $multiplicador): string
    {
        $multiplicador = Decimal::quantidade($multiplicador);

        if (! Decimal::positivo($multiplicador)) {
            throw new InvalidArgumentException('O multiplicador da fornada precisa ser maior que zero.');
        }

        return $multiplicador;
    }

    /**
     * Tira zeros e vazios, recusa negativos.
     *
     * @return array<int, string>
     */
    private function normalizarUnidades(array $unidadesPorId, string $mensagemNegativo): array
    {
        $limpos = [];

        foreach ($unidadesPorId as $id => $unidades) {
            $unidades = Decimal::quantidade($unidades ?: '0');

            if (Decimal::negativo($unidades)) {
                throw new InvalidArgumentException($mensagemNegativo);
            }

            if (Decimal::positivo($unidades)) {
                $limpos[(int) $id] = $unidades;
            }
        }

        return $limpos;
    }

    /**
     * Média ponderada entre o que já estava no estoque e o lote novo:
     *
     *   custo_unitario = (estoque_anterior * custo_anterior + custo_do_lote)
     *                    / (estoque_anterior + quantidade_do_lote)
     *
     * Se o estoque anterior estava negativo, ele é tratado como zero: o custo
     * do lote novo é o único dado confiável ali.
     */
    private function misturarLoteNoProduto(Produto $produto, string $quantidadeLote, string $custoLote): void
    {
        $estoqueAnterior = Decimal::positivo($produto->estoque_atual)
            ? (string) $produto->estoque_atual
            : '0';

        $valorAnterior = Decimal::mul($estoqueAnterior, $produto->custo_unitario);
        $novaQtd = Decimal::soma($estoqueAnterior, $quantidadeLote);

        $novoCusto = Decimal::positivo($novaQtd)
            ? Decimal::div(Decimal::soma($valorAnterior, $custoLote), $novaQtd)
            : '0';

        $produto->forceFill([
            // o estoque real segue o saldo verdadeiro, inclusive se estava negativo
            'estoque_atual' => Decimal::quantidade(
                Decimal::soma($produto->estoque_atual, $quantidadeLote)
            ),
            'custo_unitario' => Decimal::custo($novoCusto),
        ])->save();
    }

    /**
     * Desfaz uma produção lançada errada: devolve os insumos e retira as
     * unidades produzidas, a partir das movimentações que ela mesma gravou.
     * Nada é apagado — cada linha ganha o lançamento inverso. Idempotente.
     *
     * Fornada queimada não passa por aqui: aquilo é perda, e perda tem custo.
     */
    public function estornar(Producao $producao): Producao
    {
        return DB::transaction(function () use ($producao) {
            $producao = Producao::query()->lockForUpdate()->findOrFail($producao->id);

            if ($producao->foiEstornada()) {
                return $producao;
            }

            $originais = $producao->movimentacoes()
                ->whereIn('tipo', [TipoMovimentacao::Saida, TipoMovimentacao::Entrada])
                ->orderBy('id')
                ->get();

            foreach ($originais as $mov) {
                if ($mov->insumo_id) {
                    $insumo = Insumo::query()->lockForUpdate()->findOrFail($mov->insumo_id);

                    // shortcut: o custo médio do insumo não é refeito; se entrou compra
                    // com outro preço entre a fornada e o estorno, repesar aqui
                    $insumo->forceFill([
                        'estoque_atual' => Decimal::quantidade(Decimal::soma($insumo->estoque_atual, $mov->quantidade)),
                    ])->save();

                    $devolvido = $mov->quantidade;
                    $dono = $insumo;
                } else {
                    $produto = Produto::query()->lockForUpdate()->findOrFail($mov->produto_id);

                    $this->retirarLoteDoProduto(
                        $produto,
                        (string) $mov->quantidade,
                        Decimal::mul($mov->quantidade, $mov->custo_unitario),
                    );

                    $devolvido = Decimal::mul($mov->quantidade, '-1');
                    $dono = $produto;
                }

                $dono->movimentacoes()->create([
                    'tipo' => TipoMovimentacao::Ajuste,
                    'quantidade' => Decimal::quantidade($devolvido),
                    'custo_unitario' => Decimal::custo($mov->custo_unitario),
                    'observacao' => 'Estorno da produção de '.$producao->data->format('d/m/Y'),
                    'origem_id' => $producao->id,
                    'origem_type' => Producao::class,
                ]);
            }

            $producao->forceFill(['estornada_em' => now()])->save();

            return $producao;
        });
    }

    /**
     * O inverso de misturarLoteNoProduto: tira o lote da média.
     *
     *   custo_unitario = (estoque * custo_atual - custo_do_lote)
     *                    / (estoque - quantidade_do_lote)
     *
     * Se o lote já foi vendido e não sobra base positiva, o custo fica como
     * está: é o último número confiável.
     */
    private function retirarLoteDoProduto(Produto $produto, string $quantidadeLote, string $custoLote): void
    {
        $base = Decimal::positivo($produto->estoque_atual) ? (string) $produto->estoque_atual : '0';
        $novaBase = Decimal::sub($base, $quantidadeLote);
        $valor = Decimal::sub(Decimal::mul($base, $produto->custo_unitario), $custoLote);

        $novoCusto = Decimal::positivo($novaBase) && Decimal::positivo($valor)
            ? Decimal::div($valor, $novaBase)
            : (string) $produto->custo_unitario;

        $produto->forceFill([
            'estoque_atual' => Decimal::quantidade(Decimal::sub($produto->estoque_atual, $quantidadeLote)),
            'custo_unitario' => Decimal::custo($novoCusto),
        ])->save();
    }

    /**
     * Insumos que ficariam negativos com essa fornada.
     * Só para avisar na tela — a produção acontece de qualquer jeito.
     *
     * @param  array<int, string|null>  $recheios  [receita_recheio_id => unidades]
     * @param  array<int, string|null>  $tamanhos  [receita_tamanho_id => unidades]
     * @return array<int, array{nome: string, falta: string, unidade: string}>
     */
    public function insumosInsuficientes(Receita $receita, string $multiplicador = '1', array $recheios = [], array $tamanhos = []): array
    {
        try {
            // conta o consumo mesmo se as quantidades passarem da fornada:
            // a produção recusa depois, mas o aviso de estoque já serve
            $plano = $this->simular($receita, $multiplicador, $recheios, $tamanhos, validarMassa: false);
        } catch (InvalidArgumentException) {
            return [];
        }

        // soma por insumo: a Nutella pode estar na massa e no recheio
        $necessarios = [];

        foreach ($plano['consumos'] as $consumo) {
            $id = $consumo['insumo']->id;
            $necessarios[$id] = [$consumo['insumo'], Decimal::soma($necessarios[$id][1] ?? '0', $consumo['quantidade'])];
        }

        $faltando = [];

        foreach ($necessarios as [$insumo, $necessario]) {
            $disponivel = (string) $insumo->estoque_atual;

            if (Decimal::menor($disponivel, $necessario)) {
                $faltando[] = [
                    'nome' => $insumo->nome,
                    'falta' => Decimal::quantidade(Decimal::sub($necessario, $disponivel)),
                    'unidade' => $insumo->unidade_base->sufixo(),
                ];
            }
        }

        return $faltando;
    }
}
