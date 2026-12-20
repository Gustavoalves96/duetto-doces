{{--
    Painel todo na cor do logo, só no tema claro (no escuro o creme ofuscaria).
    Troca as variáveis do Filament em vez de pintar componente por componente:
    o "branco" de cartões, tabelas, campos e modais vira creme, e os cinzas
    claros (cabeçalho de tabela, item ativo do menu) viram um creme mais escuro.
--}}
<style>
    html:not(.dark) {
        --color-white: #f5e8d5;
        --gray-50: #efdec6;
        --gray-100: #e8d4b8;
        scrollbar-color: #cdb498 transparent; /* sem isso o trilho da rolagem fica branco no Windows */
    }
    html:not(.dark) .fi-body { background-color: #f5e8d5; }
</style>
