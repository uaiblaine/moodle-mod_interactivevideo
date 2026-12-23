# Revisão: race conditions e performance em escala de cluster — mod_interactivevideo

> **Adendo 2 (2026-08-11, mesmo dia):** revisão dos commits que entraram após a base
> (`f6778cc..3a6507a`, 23 commits da sessão de segurança) e auditoria dos 15 plugins `local_iv*`
> \+ `mod_flexbook` que dependem do mod. Ver **Parte 4** (o que mudou e impacto no plano) e
> **Parte 5** (compatibilidade com os dependentes e revisões no plano). Conclusão curta: **com as
> revisões da Parte 5, nada do plano quebra os plugins extras** — a única mudança que quebraria
> (índice UNIQUE em `interactivevideo_log`) foi retirada e substituída. O resto vira handoff
> documentado para os desenvolvedores dos plugins.

Data: 2026-08-11. Base: `main` (f6778cc, pós-1.9.4 + PR #3 + PR #4).
Método: investigação dirigida + revisão multi-agente em 5 dimensões (volume de requisições no
cliente, custo de queries do hot path, corridas residuais, locking/sessão em cluster, coerência de
caches), com verificação adversarial de cada achado. 26 achados confirmados, 0 refutados.
Contexto motivador: cluster com centenas de milhares de usuários; sintomas relatados foram
(a) concorrência sobrescrevendo dado real e (b) volume de queries sobrecarregando PHP-FPM.

**Veredito geral:** o desenho do PR #3 (merge server-side por item, lock por (instância, usuário),
transação completion+log, cache populado sob o lock) está correto e nenhum verificador o refutou.
O que resta são (1) dois escritores que ficaram fora do regime de lock e um write-back de linha
inteira que desfaz as escritas deles, e (2) uma anatomia de sobrecarga clara e endereçável: 4
bootstraps completos do Moodle por page view serializados no lock de sessão, proxy oEmbed sem
cache por aluno, e ~8–10 queries evitáveis por save.

---

## Parte 1 — Corridas residuais (o que ainda sobrescreve dado real)

### 1.1 [ALTA] `update_watchedpoint`/`update_timeended` escrevem sem lock; todo escritor com lock grava a linha inteira e reverte essas escritas

- `ajax.php:442` e `ajax.php:461` fazem `set_field` em `interactivevideo_completion` **sem** o
  completion lock, violando o invariante documentado em `locallib.php:275` ("Every writer of a
  completion row must hold this lock").
- `save_progress` lê a linha **inteira** sob o lock (`locallib.php:588`) e grava a linha inteira de
  volta com `update_record` (`locallib.php:664`) — incluindo `lastviewed` e `timeended`, que ele
  nunca altera. `delete_completion_data` (:1944) e `override_completion_xp` (:2085) têm o mesmo
  formato.
- Interleaving: save lê a linha (timeended=0) → vídeo termina, `update_timeended` grava
  timeended=now → save comita a foto velha → **timeended volta a 0**. Como
  `custom_completion::get_state('watchtillend')` lê `timeended` direto do banco
  (`classes/completion/custom_completion.php:141-152`), o próximo `update_state` **revoga a
  conclusão da atividade** que o aluno ganhou. `lastviewed` (ponto de retomada) regride do mesmo
  jeito a cada pausa concorrente.
- Gatilho real: o lock de sessão do Moodle serializa requisições da MESMA sessão, então a corrida
  exige concorrência entre sessões — mesmo aluno em dois dispositivos (app móvel via token +
  navegador, cenário que `view.php:51-54` suporta), duas sessões de navegador, ou professor agindo
  na linha do aluno enquanto ele assiste. Em centenas de milhares de usuários isso é rotina, e é a
  classe exata do sintoma "dado real sobrescrito".

**Correção recomendada (confrontada):**
- **Opção A — write-back magro (recomendada):** os três escritores com lock passam a gravar um
  objeto contendo apenas `id` + as colunas que computam (`completeditems`, `completiondetails`,
  `xp`, `completionpercentage`, `timecompleted`). `update_record` só grava propriedades presentes
  no objeto, então `lastviewed`/`timeended` ficam intocados. Custo zero por requisição, remove o
  clobber para os três escritores de uma vez, e os dois endpoints quentes continuam livres de lock
  (last-writer-wins por coluna é aceitável para ambos os campos).
- **Opção B — lock nos dois endpoints:** correto também, mas adiciona aquisição de lock à
  requisição mais frequente do plugin (pausa/saída de página) — exatamente onde queremos reduzir
  custo. Só vale se a Opção C abaixo (cache) exigir.
- **Complemento obrigatório ao adotar A:** o registro que vai para o cache em `set_userprogress_cache`
  passa a poder carregar `lastviewed`/`timeended` velhos (lidos antes do set_field concorrente).
  Ou remova as duas colunas de `COMPLETION_COLUMNS` (lendo-as do banco quando necessário), ou
  releia a linha final antes de setar o cache (1 query barata sob o lock). Sem isso, o cache serve
  o valor velho por até 3600 s (TTL) — achado 1.2.

### 1.2 [MÉDIA] A mesma corrida ressuscita o valor velho no cache MUC por até 1 h

`update_watchedpoint`/`update_timeended` fazem invalidate-após-write, mas sem lock a invalidação
pode cair entre a leitura de um escritor com lock e o `set_userprogress_cache` dele — o cache é
re-populado com a foto anterior e servido por todo o TTL. Resolvido de graça pelo complemento da
Opção A acima.

### 1.3 [MÉDIA] Deleções sem lock: `delete_progress_by_id`/`_by_ids`, reset de curso e privacy provider

Um professor deleta o progresso enquanto o aluno responde: o `save_progress` concorrente
(a) re-publica o registro deletado no cache como fantasma e (b) comita uma linha nova de
`interactivevideo_log` referenciando o completion deletado — que o reconciler depois usa como
evidência para **recriar** o registro. A deleção do professor é silenciosamente desfeita. No
privacy provider, uma linha de log com dado pessoal pode ser comitada **depois** da execução do
apagamento GDPR. Correção: envolver cada par (instância, usuário) no completion lock, exatamente
como `delete_completion_data` já faz (`locallib.php:1918`).

### 1.4 [MÉDIA] `save_log` está inteiramente fora do regime de lock — e o reconciler promove rascunho a conclusão

- `save_log` (`locallib.php:1183-1207`) é check-then-insert sem lock, com chave natural
  (userid, annotationid) diferente da usada pelo `save_progress`
  (userid, annotationid, **completionid**), e com `completionid` vindo **do cliente**
  (`base.js:1627`). Sem índice único, dois dispositivos podem inserir duplicatas; a partir daí,
  `get_record` cai no caminho "multiple matches" e updates/leituras subsequentes acertam uma linha
  arbitrária — a resposta mais nova do aluno some intermitentemente da tela.
- **Achado novo e importante do verificador:** o segundo passe do reconciler
  (`completion_reconciler.php:235-299`) promove **toda** annotationid logada a item concluído com
  XP integral — e o único chamador de `saveLog` no tree (`plugins/contentbank/amd/src/main.js:327`)
  grava justamente **estado de rascunho de H5P quando `!annotation.completed`**. Rodar o
  reconciler hoje converte tentativas inacabadas em conclusões com XP cheio, para todos os usuários
  com estado H5P salvo. O reconciler precisa distinguir linha de rascunho/estado de linha de
  detalhe de conclusão antes de promover.
- Correção: resolver `completionid` server-side (nunca confiar no valor do payload), tomar o
  completion lock em volta do check-then-insert, usar a mesma chave do `save_progress`, e — após
  um dedupe histórico — criar índice único em (userid, annotationid, completionid).

### 1.5 [MÉDIA] Criação degradada sem lock + reconciler que nunca roda sozinho

- No timeout do lock, `get_or_create_completion` degrada para create sem serialização (decisão
  documentada; sem índice único em (cmid, userid)). Só que a rede de segurança — o dedupe do
  reconciler — só existe via `cli/reconcile_completion.php`: **não há `db/tasks.php`**. Em um
  cluster onde timeout de lock é exatamente o sintoma sob investigação, duplicatas acumulam e o
  progresso do aluno "alterna" entre linhas até alguém lembrar do CLI. Correção: empacotar o
  dedupe como scheduled task (após o guard do item 1.4).
- **Bug pontual:** `get_progress` passa `lockheld=true` incondicionalmente
  (`locallib.php:412`) — quando a própria aquisição em :410 retornou `false`, um registro ausente
  é criado **sem lock nenhum**. Caminho de leitura não deveria criar linha sem serialização:
  passar o estado real do lock (`$lock !== false`) e, sem lock, degradar para leitura pura.

### 1.6 [BAIXA] `grade_update` fora do lock empurra valor capturado

Dois saves do mesmo usuário podem liberar o lock na ordem A,B e executar `grade_update` na ordem
B,A — o gradebook fica com a nota velha enquanto `xp` guarda a nova, possivelmente para sempre se
foi o último save. Correção barata: recalcular a partir do estado atual do banco na hora do
`grade_update` (um `get_field` de xp após soltar o lock), tornando a escrita idempotente como o
`update_state` já é. Nota: `override_completion_xp` roda o grade_update DENTRO do lock — os dois
escritores nem compartilham disciplina de ordenação hoje.

### 1.7 [MÉDIA] Timeout do lock (10 s) == timeout do AJAX no cliente (10 s)

Sob contenção o cliente aborta e faz rollback otimista **no mesmo instante** em que o servidor
tem mais chance de estar comitando — o aluno vê "falha" para um save que aconteceu, re-responde
(gera segunda escrita) ou sai achando que perdeu progresso. É a percepção de "dado sobrescrito"
mesmo com merge correto. Correção: orçamento do servidor estritamente menor que o do cliente —
lock 2–3 s (falha rápida com a exceção `locktimeout` que o cliente já renderiza) e cliente 30 s.
Libera workers em vez de estacioná-los 10 s.

---

## Parte 2 — Performance (anatomia da sobrecarga de PHP-FPM)

### 2.1 [ALTA] Lock de sessão segurado a requisição inteira; os 3 POSTs do init serializam por usuário

`ajax.php` não define `READ_ONLY_SESSION` nem chama `\core\session\manager::write_close()`. Toda
requisição segura o write lock da sessão do início ao fim (core `manager.php:120-124`). Os três
POSTs "paralelos" do init (`viewannotation.js:345-391`) serializam server-side: latência ~3× e
cada requisição na fila ocupa um worker PHP-FPM — no handler Redis, poll de ~100 ms por até 120 s.
Pior: ações lentas rodam sob o lock (curl externo em `get_from_url`; poll de completion lock de
até 10 s em `save_progress`) — uma requisição lenta enfileira todas as seguintes do mesmo player.
É o mecanismo direto do sintoma "muitos processos enfileirados".

**Correção em duas etapas:**
- (a) Universal e barata: `write_close()` logo após `require_sesskey()`/`require_login()` para
  toda ação exceto os ramos guest/preview de `get_progress`/`save_progress` (únicos que escrevem
  `$SESSION`). Funciona em qualquer handler, sem opt-in de `$CFG`.
- (b) Estrutural: `define('READ_ONLY_SESSION', true)` antes do config.php +
  `restart_with_write_lock()` nos dois ramos guest — o padrão exato do core em
  `external_api::call_external_function`. Só tem efeito com
  `$CFG->enable_read_only_sessions` + handler redis/database; entregar (a) incondicionalmente e
  (b) como caminho de escala.

### 2.2 [ALTA] 3 bootstraps redundantes por page view: o init re-busca o que o view.php já computou

Cada page view de aluno custa **4 requisições PHP dinâmicas onde 1 bastaria**: `view.php` já
chama `get_items()` (linha 127, jogando fora tudo menos `type`), já roda o equivalente de
`get_all_activitytypes()` (linha 117) e já carrega estado de conclusão — e o JS re-pede os três
via POST. O padrão de embedding já existe no próprio arquivo (`doptions` na linha 534).
Correção: embutir os três payloads no render inicial (items, progresso via
`get_progress()` server-side — que é cacheado — e contenttypes na variante `fromview=true`),
mantendo as ações AJAX para os fluxos mobile/embed; o JS prefere o dado inline quando presente.
Alternativa menos invasiva: colapsar em uma ação `init_data` única (remove 2 dos 3 bootstraps).
Em 100k alunos iniciando numa janela de 5 min (~330 views/s), isso é a diferença entre ~330 e
~1300+ req/s de bootstrap completo — o maior contribuinte individual do sintoma.

### 2.3 [ALTA] `get_from_url`: proxy oEmbed sem cache e sem timeout total, por aluno, sob o lock de sessão

Para ~8 providers (SoundCloud, Rumble, Rutube, Spotify, Panopto, Bunny, Viostream, oEmbed
genérico), o `load()` do player dispara 1 POST `get_from_url` **por aluno por view**, e o handler
(`ajax.php:77-79`) faz `new curl(); $curl->get($url)` sem cache — 100k alunos numa aula popular =
100k requisições HTTPS idênticas de saída (auto-DDoS no provider, que responde com rate limit). O
curl do Moodle define só `CURLOPT_CONNECTTIMEOUT=30`, **sem `CURLOPT_TIMEOUT`** — provider que
aceita a conexão e trava prende o worker além do `max_execution_time` (curl bloqueado não conta
tempo de CPU), segurando o lock de sessão e enfileirando os demais POSTs do aluno.
Correção: cache MUC de aplicação (`oembed_by_url`, chave sha256 da URL — evita `:` —, TTL 1–24 h)
consultado antes do curl + `CURLOPT_TIMEOUT => 10` via array de opções (a classe curl do 5.1 não
tem `settimeout()`). Converte 100k saídas em ~1 por vídeo por TTL.
(Nota do verificador: o par `get_vdocipher` duplo é custo de formulário de autoria, não de aluno.)

### 2.4 [ALTA] Estado de conclusão recomputado 3–4× por save

- `save_progress` chama `update_state(COMPLETION_UNKNOWN)` (2 derivações completas internas) e
  depois **mais um** `internal_get_state()` só para popular o JSON de resposta
  (`locallib.php:766`; mesmo padrão em `update_timeended`, `ajax.php:470`). Cada passe custa
  3–5 queries (cmc/cmv, re-leitura da linha por regra custom, 2 de grade quando há critério de
  nota).
- Correção dupla: (i) substituir o `internal_get_state` final por
  `$completioninfo->get_data($cm, false, $userid)->completionstate` — cache hit puro no caminho
  do próprio aluno (o dominante), 0 queries; (ii) passar `COMPLETION_COMPLETE` como
  possibleresult quando `$markdone` (marcar item só move critérios em direção a completo — mesmo
  padrão do forum) e `COMPLETION_UNKNOWN` quando desfazendo. Economia combinada: ~4–7 queries por
  save pós-conclusão. Ressalva documentada pelo verificador: com override manual de conclusão,
  `get_data` reporta o COMPLETE armazenado do override em vez de re-derivação — que é o valor que
  o core reporta em todo lugar; comportamento aceitável, registrar no call site.

### 2.5 [ALTA→consolidado] ~8–10 queries evitáveis por save_progress

| # | Fonte | Custo | Correção |
|---|-------|-------|----------|
| 1–2 | `get_completion_items()` lê `interactivevideo` + `interactivevideo_items` com SELECT * (arrasta `content`/`text1-3`, dezenas de KB) fora do cache | 2 queries, a mais pesada em bytes do request | ler via `iv_items_by_cmid` (mesmo shape que `custom_completion` já usa) — **depende de 2.7** |
| 3 | threshold `get_field('interactivevideo','completionpercentage')` (:652) re-lê linha já lida em :301 | 1 query | buscar `id, starttime, endtime, completionpercentage` de uma vez |
| 4 | `get_coursemodule_from_instance` duplicado (ajax.php:188 e locallib.php:720) | 1 query | parâmetro opcional `$cm` em `save_progress` |
| 5 | `grade_item::fetch` + `grade_update` re-busca o mesmo item | 1 query | `update_raw_grade()` no item já buscado (com guard `is_locked()`) |
| 6 | `completion_info` com stdClass nu força `get_course` interno | 1 query | passar `get_course($courseid)` |
| 7–10 | recomputação de estado (item 2.4) | 3–5 queries | get_data + possibleresult hint |

### 2.6 [ALTA/MÉDIA] Perfil do lock factory em escala

- Postgres: poll de `pg_try_advisory_lock` a cada 10–250 ms na **mesma** conexão `$DB`
  (~4–8 queries/s por waiter, worker ocupado o tempo todo). MySQL: `GET_LOCK` bloqueia
  server-side, sem polling. `db_record` (se configurado): 3 queries por acquire + UPDATE por
  release, **linha permanente em `lock_db` por par (instância, usuário)** — tabela core que
  normalmente tem dezenas de linhas — e um check-then-insert não atômico que pode fatalizar a
  requisição na primeira aquisição concorrente de uma chave nova.
- A premissa "o site usa db_record" era falsa. **Respondido em 2026-08-15: o cluster fixa
  `postgres_lock_factory`.** O ramo `db_record` acima não se aplica; o de Postgres sim, e a medição
  no core dá média ~130 ms entre polls (`usleep(rand(10000, 250000))`), ~7,7 queries/s por waiter, na
  mesma conexão `$DB`. Detalhe completo na nota de implantação 3.
- Independente do factory: `get_progress` toma o lock com timeout cheio de 10 s em **todo** cache
  miss — leitores colidindo com um escritor (ou entre si) queimam até 10 s de worker para encher
  cache. O caminho degradado (`$lock === false` → leitura direta sem cachear) já existe e está
  correto; basta **timeout 0–1 s** no lock do caminho de leitura.

### 2.7 [ALTA] Invalidação de `iv_items_by_cmid` delegada a um POST fire-and-forget do navegador

De todos os caminhos de escrita em `interactivevideo_items`, só o `delete_item` invalida o cache
server-side. Formulário principal de add/edit, bulk upload, `copy_item`, `quick_edit_field`,
`import_annotations`, o WS de skipsegment e o contentbank dependem de o **editor JS** disparar
`action=update_ivitems_cache` depois do save — sem retry, sem tratamento de erro. Se esse POST se
perde (aba fechada, rede, o próprio FPM saturado), o cache — **sem TTL** — fica stale
indefinidamente: playback dos alunos e o denominador de conclusão em `custom_completion` passam a
usar um conjunto fantasma de itens para a turma inteira. Correção: helper único de
invalidação/refresh chamado por todo caminho PHP de escrita (a função `update_ivitems_cache()` em
`locallib.php:1672` já é exatamente esse helper — e hoje é **código morto**, nem a ação AJAX
homônima a chama). Pré-requisito para 2.5 itens 1–2.

### 2.8 [MÉDIA] Conjuntos vazios nunca são cacheados

Os quatro leitores de `iv_items_by_cmid` testam `if (!$items)` / `if (empty($items))` — atividade
com zero interações re-consulta o banco **e re-grava o cache** a cada requisição (get + query +
set no Redis compartilhado), em todos os caminhos: player, course page inline, recompute de
conclusão, overview. Correção de uma classe de caractere: `if ($items === false)`.

### 2.9 [MÉDIA] `update_videotime` dispara a cada view quando `starttime = 0` — e no caminho crítico do player

A condição no cliente (`viewannotation.js:745`) é verdadeira sempre que `starttime` é 0 (o
default), então o POST sai **permanentemente** em toda view dessas instâncias — o servidor já
tem o guard (early-return sem escrita quando endtime está setado), então o custo é 1 bootstrap
no-op por view **mais** o `await` na inicialização (:830) atrasando o player em toda view
afetada. Correção no cliente: só postar quando o endtime embutido é realmente 0/ inválido, e
tirar o `await` do caminho crítico.

### 2.10 [MÉDIA] `displayinline` na página do curso: bug de `$sort` + bypass do cache

`lib.php:930-937` passa a lista de campos como **terceiro** argumento de `get_records` — que é
`$sort`, não `$fields`: a query faz ORDER BY em colunas incluindo um campo TEXT e busca todas as
colunas (`completiondetails` pode ter dezenas de KB), por atividade inline por page view do curso
— a página mais quente do site. Correção: usar `interactivevideo_util::get_progress()`
(cache-first) ou no mínimo mover a string para o quarto parâmetro.

### 2.11 [MÉDIA] Padrões de requisição por interação e no modal do curso

- Responder 1 interação H5P/contentbank custa até 4 requisições sequenciais seguradas pelo lock
  de sessão: fragment render, `save_progress`, `format_text` (feedback pass/fail) e `save_log`
  (estado H5P). Correções: aceitar payload de log opcional dentro de `save_progress` (o lock já
  está tomado lá — também elimina um ciclo lock/unlock) e pré-formatar o feedback server-side no
  fragment (é estático por anotação).
- O modal da página do curso carrega o `view.php?embed=1` inteiro por clique (cascata completa da
  Parte 2.2) + `get_cm_completion` a cada fechamento + possível reload da página do curso inteira
  quando há availability. Correções: postMessage do estado final do embed para o pai; reload só
  quando a conclusão realmente mudou na sessão do modal.

### 2.12 [MÉDIA] Migração estrutural: external functions + `readonlysession` + batching do core/ajax

Migrar o hot path de aluno (`get_items`, `get_progress`, `get_all_contenttypes`, `save_progress`,
`update_watchedpoint`, `save_log`) para `classes/external/*` com `'ajax' => true` e
`'readonlysession' => true` compra três coisas que o script custom não tem: sessão read-only por
função sem código próprio, **batching de várias chamadas em UM POST** via core/ajax (o trio do
init vira uma requisição), e o envelope de erro padrão (aposenta o sniffing de erro-em-HTTP-200
que o `base.js` faz hoje). O plugin já tem `classes/external/` iniciado. Restrições conhecidas:
`execute_returns` é allowlist (enumerar todo campo que o JS lê), bump de versão para
`db/services.php`, e o ganho de sessão depende de `$CFG->enable_read_only_sessions`. Os fluxos
guest/preview ficam num function separado não-readonly ou permanecem no `ajax.php`.

### 2.13 Requisitos de deployment em cluster (documentar; nenhum é defeito de código)

- **Store MUC compartilhado obrigatório** para `userprogress` e `iv_items_by_cmid` (Redis
  recomendado). Com cache por nó (APCu no application mode, cachedir local), `get_progress` serve
  progresso stale de outro nó por até 1 h — hazard **só de leitura**: o `save_progress` nunca lê
  o cache, re-lê o banco sob o lock, então dado armazenado não corrompe (o verificador rebaixou
  esta hipótese como explicação do sintoma de sobrescrita).
- **PgBouncer em transaction pooling quebra silenciosamente o completion lock** (advisory locks
  são de sessão). O Moodle já exige session pooling para a conexão principal, mas sites que
  moveram sessões para Redis e puseram transaction pooling verão só os locks deste plugin
  falharem — modo de falha silencioso; documentar.
- Espaço de chaves advisory de 28 bits é compartilhado com cron/adhoc/caches do core: colisão
  falsa rara pode custar 10 s + `locktimeout` num save (~poucos por milhão). Só conhecimento de
  triage; retry resolve.
- `$CFG->lock_factory` confirmado: `postgres_lock_factory` (ver 2.6 e a nota de implantação 3).

### 2.14 Invariante a preservar

Durante playback contínuo o plugin **não faz nenhuma** requisição HTTP (loops de
requestAnimationFrame/setInterval são todos client-side). É a arquitetura certa para essa escala —
qualquer feature futura de "progresso ao vivo" deve usar os savepoints de pausa/saída, nunca um
timer com fetch.

---

## Estado da execução (2026-08-15)

**P0 e P1 completos**, mais um item que só apareceu durante a execução (P0-2b). **P2 pela metade** —
só as notas de implantação. Tudo na branch `claude/plugin-race-conditions-performance-84eb10`,
**89 testes verdes nas duas pontas do range suportado** (4.01/PHP 8.1 e 5.02, mais o 5.01 do padrão),
cada teste novo com controle e mutation-testado.

| Item | Estado | Commit |
|---|---|---|
| P0-1 write-back magro + saneamento do cache | feito | `6d9578f` |
| P0-4 guard do reconciler (item graduável) | feito | `0c52a3b` |
| P0-4 guard do reconciler (evidência = detalhe vivo) | feito | `81b418e` |
| P0-2 lock nas deleções de progresso | feito | `b6054d4` |
| P0-5 `get_progress` não cria linha sem lock | feito | `b6054d4` |
| P0-3 `save_log` com lock + completionid server-side | feito | `708f0d2` |
| P0-2b lock no privacy (dois caminhos por usuário) | feito | `708f0d2` |
| Correções da revisão adversarial (5 defeitos) | feito | `b833d00` |
| P1-1 `write_close` no `ajax.php` | feito | `ca92f61` |
| P1-3 cache + timeout no `get_from_url` | feito | `4299b8f` |
| P1-2 payloads do init embutidos no `view.php` | feito | `e814857` |
| P1-4 invalidação do cache de itens + leitura unificada | feito | `e983884` |
| P1-4 consolidação de queries do save (17→14 medido) | feito | `f70560d` |
| P1-5 orçamentos de lock (save 3 s, leitura 1 s, cliente 30 s) | feito | `cafa923` |
| `update_videotime`: guard no cliente + saída do `await` | feito | `d93372b` |
| `update_videotime`: a segunda cópia do guard, no editor | feito | `c476245` |
| `displayinline`: `$sort` → `$fields` | feito | `586d058` |
| P2-3 notas de implantação em cluster | feito | abaixo |
| P2-4 feedback pass/fail pré-formatado no fragment | feito | `1c374b6` |
| P2-4 fusão `save_progress`+`save_log` | **recusado**, ver abaixo | — |
| P2-1 render da interação fora do lock de sessão (o `core_get_fragment`) | feito | `e5366ed` |
| P2-1 `READ_ONLY_SESSION` no `ajax.php` (a metade de sessão da migração) | feito | `28fd928` |
| P2-1 migração do resto do `ajax.php` para external functions | **recusado**, ver abaixo | — |
| P2-2 reconciler como task agendada (sem promover rascunho) | feito | `2fa2e16` |
| 2.11 `get_cm_completion` no fechamento do modal | **recusado**, ver abaixo | — |

Fora do plano, decididos durante a execução e registrados nos commits: a erasure de atividade inteira
e o reset de curso continuam em massa (um lock por aluno numa coorte é um lock por linha, e não fecha
a janela de um save que começa *depois*); a resolução duplicada do course module e a troca de
`grade_update()` por `update_raw_grade()` não foram feitas — a primeira exigiria mudança de assinatura
(fatal no `mod_flexbook`) ou um memo estático que sobrevive entre testes, a segunda mexeria no caminho
de gravação de nota por uma query.

A revisão adversarial da rodada de P1 levantou 13 candidatos e confirmou **um**: o guard do
`update_videotime` existe em **duas** cópias, e a primeira leva só corrigiu a do player. A do editor
(`amd/src/editannotation.js`) é a mais cara por requisição — o autor tem a capability que pula o
early-return do servidor, então a requisição gravava as duas colunas de volta sem mudança e chamava
`course_modinfo::purge_course_module_cache()`, que zera o `cacherev` e faz o próximo render da página
do curso reconstruir o cache de **todos** os módulos do curso. Corrigido em `c476245`. A lição é a
mesma que a Parte 5 já registra sobre regras duplicadas: nada no pipeline compara as duas cópias.

Fora do plano na rodada de P1, e também deliberado: em `viewannotation.js` a normalização logo abaixo
do guard usa `>` onde o guard usa `>=`, então um `starttime` exatamente igual à duração é apontado
como inválido e enviado sem correção. É herdado, não é alcançável por nenhuma janela que o formulário
produza, e consertar pede um teste daquele caminho — que hoje não existe.

Dois chips abertos: a lacuna de arquivos do privacy provider (apaga linhas, deixa os uploads no disco,
e não os exporta) e o `mod_flexbook` — este último **já executado** numa sessão à parte, branch
`security/authorisation-and-races`, 15 commits; os 65 testes dele passam contra esta branch, então as
duas são compatíveis.

### O que a investigação do P2-4 mudou no plano (2026-08-15)

Ao medir a cascata de requisições de **uma** interação respondida, três coisas do plano se mostraram
desatualizadas ou erradas, e apareceram duas novas:

- **A cascata não é de 4 requisições, e a ordem do plano está invertida.** Com `savecurrentstate`
  ligado são até 6, e a primeira é um `get_logs_by_userids` **awaited** que bloqueia antes mesmo do
  fragment — ele não estava na lista. Além disso o `format_text` sai **imediatamente** no evento xAPI,
  enquanto o `save_progress` está atrás de um `setTimeout` de 1500 ms; com `forceonpassing` o
  `save_log` chega antes dos dois.
- **"Seguradas pelo lock de sessão" já não vale** para a maioria delas: o `write_close` do `ca92f61`
  cobre tudo menos `save_progress`. O texto do 2.11 é anterior a esse commit.
- **[NOVO] O `core_get_fragment` é o único que ainda segura o lock de sessão no caminho de render.**
  Ele é declarado no core com `'ajax' => true` e **sem** `'readonlysession'`, e nunca passa pelo
  `ajax.php`, então o `write_close` não o alcança. É o alvo mais gordo que sobrou nessa frente, e
  corrigir exige mover o fragment para uma external function nossa — não dá para mudar o serviço do
  core.
- **[NOVO, handoff] `local_ivquestion` dispara um `format_text` por opção selecionada** dentro de um
  `Promise.all` (`amd/src/question-behavior.js:160-176`), no caminho de resposta do aluno: N
  bootstraps para uma resposta, contra 1 do contentbank. Mesmo armazenamento estático por anotação,
  então o mesmo tratamento de fragment se aplica. É o lugar onde esse padrão realmente custa.

**Por que a fusão `save_progress`+`save_log` foi recusada.** Ela é implementável — bastaria extrair o
corpo travado do `save_progress` para um método protegido e expor um método público novo, sem mexer em
assinatura nenhuma. Mas o ganho não existe do jeito que o plano supunha: o `save_progress` **já grava
`interactivevideo_log` dentro da própria transação**. O `save_log` separado não é a mesma escrita nem
o mesmo momento — ele dispara no *fechamento* da interação, o `save_progress` num timer de 1500 ms, e
nos ramos forçados chegam em ordem inversa. Fundi-los mudaria **quando** o rascunho é persistido, que
é comportamento de retomada visível para o aluno, em troca de uma requisição. Não compensa.

**Sobre o modal do curso:** a segunda metade do item 2.11 ("recarregar só quando a conclusão mudou")
**já está implementada na prática** — o `withavailability` só é aplicado quando a atividade estava
incompleta ao abrir o modal, então o reload já é condicionado à transição incompleto→completo. O que
sobra de desperdício é o POST `get_cm_completion` incondicional no fechamento. Prioridade baixa, e
estreitar o reload errado esconde do aluno o conteúdo que ele acabou de desbloquear.

### O que o P2-1 vale hoje, medido (2026-08-15)

O plano prometia três coisas à migração do hot path para external functions. Duas delas foram
entregues por outros itens antes de a migração acontecer, e a terceira ficou mais cara do que parecia.
Cada afirmação abaixo foi medida contra o código, não estimada.

**Batching: já não há burst para fundir.** O `view.php` embute `#ivinititems`, `#ivinitprogress` e
`#ivinitcontenttypes` (P1-2), e o `viewannotation.js` os prefere — o fallback para o `ajax.php` só roda
quando um bloco falta ou não parseia. O estado estacionário de um page view, num provedor sem oEmbed e
com a janela do vídeo já resolvida, é **uma requisição dinâmica**. O único par sequencial que sobrou é
`get_logs_by_userids` seguido do render, na abertura de uma interação (`base.js:1487` é *awaited*
antes do fragment). E fundi-los tem contraindicação: o `lib/ajax/service.php` **interrompe o lote no
primeiro erro** quando há cookies, e o `core/ajax` rejeita a chamada que falhou **e todas as
seguintes** com a mesma exceção. Trocar um round trip por um modo de falha compartilhado entre duas
chamadas independentes não é troca boa.

**Sessão read-only: comprada sem migrar nada.** O `readonlysession` do `db/services.php` resolve, no
core, para duas coisas: o `READ_ONLY_SESSION` que o `lib/ajax/service.php` declara antes do
`config.php`, e o `restart_with_write_lock()` que o `external_api::call_external_function` chama para
toda função que não declarou a chave. As duas estão disponíveis para um script comum, e é o que o
`ajax.php` faz agora — 30 das 32 ações deixam de tomar o lock, as duas que escrevem em `$SESSION` o
retomam. A varredura que autoriza isso: no plugin inteiro e nos cinco subplugins, as **únicas**
escritas em `$SESSION` são `locallib.php:874-892` (`get_progress`) e `locallib.php:1087-1116`
(`save_progress`), ambas no ramo guest/preview. Vale nos dois casos lembrar que esse ganho depende de
`$CFG->enable_read_only_sessions`, que vem comentado no `config-dist.php` — a migração tinha
exatamente a mesma condição.

**Envelope de erro padrão: o único ganho incondicional, e o caro.** Aposentar o sniffing de
erro-em-HTTP-200 do `base.js` exige mover **18 call sites** neste repo mais **7 em seis dependentes**
(três deles dentro de bundles que não têm `amd/src`, e **cinco dependentes não têm `amd/src` nenhum** —
`ivanalytics`, `ivaudiotrack`, `ivplaylist`, `ivtranscript`, `ivvideotrack`), e reescrever o retorno de
cada ação como allowlist. O consumo hoje é estreito — o `save_progress` devolve a linha de conclusão
inteira e o JS lê só `overallcomplete`; os retornos de `update_watchedpoint` e `update_videotime` não
são lidos por ninguém — mas "estreito neste repo" não é a restrição: o `local_ivpdfviewer` já lê do
`save_log` um campo que aquele endpoint nunca emitiu, que é exatamente a forma como uma allowlist
falha, em silêncio.

**Decisão.** Migrado o render da interação, que era o único endpoint inalcançável de outra forma;
comprada a metade de sessão pela constante; o resto do `ajax.php` fica onde está. Revisitar quando o
fork puder reconstruir o AMD de todos os dependentes — o `mod_flexbook` já fez essa migração inteira
(vinte external functions, sem `ajax.php`), e o que a torna barata lá é ele ser dono do JS dos próprios
content types.

### Por que o POST do modal não foi estreitado (2026-08-15)

O POST é incondicional no sentido do plano, mas três condições já o limitam: precisa de `$card` (o
link pelo nome da atividade passa `null` e nunca posta), precisa de `.automatic-completion-conditions`
no card — que o core só emite em `{{#isautomatic}}`, portanto **conclusão manual nunca posta** — e
retorna cedo quando o player não ficou pronto. Ele também **já roda sem o lock de sessão**, porque
`get_cm_completion` não está na lista de exceção do `write_close`.

O que impede o estreitamento é o que a resposta atualiza: não é só a flag geral, é a **lista de
condições** do card. Todo sinal disponível no cliente reporta a flag geral — `save_progress` e
`update_timeended` devolvem `overallcomplete`, e o player já o lê — então um guard construído sobre
eles pularia o POST exatamente quando uma condição foi cumprida sem a atividade completar, deixando o
card mostrando estado velho. E o primeiro fechamento não é pulável de jeito nenhum: o `completionview`
dispara durante o carregamento do próprio embed, **depois** de o card ter sido renderizado.

Sobra o segundo fechamento do mesmo modal sem escrita nenhuma entre eles. Fechar esse caso pede um
flag de sujeira cobrindo os 18 sites que postam, em dois arquivos, para economizar uma requisição que
já não segura lock — registrado, não construído.

### P2-3 — Notas de implantação em cluster

Nenhum item aqui é defeito de código. São condições do ambiente sem as quais o trabalho acima não
entrega o que promete, e as duas primeiras falham **em silêncio**, que é o motivo de estarem escritas.

1. **Store MUC compartilhado é obrigatório**, não recomendado, para `userprogress`,
   `iv_items_by_cmid` e `oembed_by_url` (Redis serve os três). Com cache por nó — APCu em application
   mode, ou `cachedir` local — `get_progress` serve progresso de outro nó por até 1 h. O risco é
   **só de leitura**: `save_progress` nunca lê o cache, relê o banco sob o lock, então nada
   armazenado corrompe. O que o aluno vê é progresso que "volta" ao trocar de nó.
2. **PgBouncer em transaction pooling quebra o completion lock sem avisar — e com o factory
   confirmado no item 3, esta é a condição de implantação mais importante da lista.** Advisory locks
   do Postgres são de sessão, e `postgres_lock_factory` os toma na conexão `$DB` do request; em
   transaction pooling cada statement pode sair por uma conexão diferente, então o `pg_advisory_unlock`
   pode nem alcançar o backend que segurava o lock. O lock deixa de significar qualquer coisa — sem
   erro, sem log, sem sintoma além de exatamente as corridas que este trabalho fecha, o que o faria
   parecer não ter funcionado. O Moodle já exige session pooling para a conexão principal; o caso que
   morde é o site que moveu a sessão para Redis e depois "otimizou" o pooler do banco. **Verificar
   antes de medir qualquer coisa:** session pooling na conexão que o Moodle usa.
3. **`$CFG->lock_factory` — respondido pelo mantenedor em 2026-08-15: `postgres_lock_factory`,**
   fixado explicitamente em vez de `auto`. Fixar é o certo em cluster: o próprio `lock_config` avisa
   que nós diferentes podem acabar com tipos de lock diferentes por erro de instalação. E não é
   divergência do core — com `auto`, a autodetecção já escolhe `\core\lock\{dbfamily}_lock_factory`
   primeiro; `file_lock_factory` só entra se essa classe não existir, e `db_record_lock_factory` só se
   ela se declarar indisponível.

   **O que isso tira do mapa:** todo o cenário `db_record` — 3 queries por aquisição, check-then-insert
   não atômico e **linha permanente em `lock_db` por par (instância, usuário)**. Não se aplica.

   **O que isso liga**, medido em `postgres_lock_factory::get_lock()` e não estimado: o waiter faz
   `usleep(rand(10000, 250000))` entre tentativas — média ~130 ms, ~7,7 polls/s — e cada poll é um
   `SELECT pg_try_advisory_lock(...)` real na **mesma conexão `$DB`** do request. É o que torna os
   orçamentos de `cafa923` mais valiosos do que pareciam: em contenção, 10 s custavam até ~77 queries
   de poll com o worker preso o tempo todo; 1 s (leitura) custa ~8 e 3 s (save) ~23. `timeout = 0`
   seria tentativa única — o `$timeout > 0` guarda o sleep.

   **Correção ao que o plano dizia sobre colisão de chaves:** o advisory lock é de dois inteiros —
   `crc32` do *tipo* como locktype e `substr(sha1($key), 0, 7)` como token. Como o tipo aqui é
   `mod_interactivevideo_completion`, nosso espaço fica namespaced e **não** disputa os 28 bits com o
   cron e os caches do core. O risco de colisão falsa é bem menor do que 2.13 registrou.
4. **Réplicas de leitura: o lock está seguro, as leituras que ele serializa não estão.** Medido em
   2026-08-15 contra um segundo Postgres real fazendo de réplica, nas duas pontas do range.

   **O lock é seguro, e não por sorte.** O driver pgsql sobrescreve `can_use_readonly()` e abre com
   `if (preg_match('/\bpg_\w*lock/', $sql)) { return false; }`
   (`pgsql_native_moodle_database.php:320-333`, byte-idêntico em 4.5 e 5.2), então `pg_try_advisory_lock`
   e `pg_advisory_unlock` vão sempre para o primário. O core ainda tem teste de regressão nomeado para
   isso (`test_read_pg_lock_table()`). Sem esse guard iriam para a réplica — `table_names()` devolve
   `[]` para essa SQL e a lógica genérica cairia em `return true`.

   **O que falha é o resto.** Serialização + leitura obsoleta não é exclusão mútua. Medido, com a
   réplica atrasada: `get_or_create_completion()` lê a linha pela réplica, não a encontra e **cria uma
   segunda — segurando o lock corretamente**; `get_progress()` publica valores da réplica no cache
   `userprogress`, que é `MODE_APPLICATION` com TTL de 1 h, então progresso zerado é servido a todos os
   nós por uma hora; `custom_completion::get_state()` roda depois do `grade_update()`, que costuma
   passar de 1 s e portanto do pin, e o core grava conclusão como incompleta; a recuperação de
   `iv_items_by_cmid` recusa a resposta do aluno e **regrava a lista obsoleta num cache sem TTL**.

   **Mitigação operacional, uma linha, fecha quase tudo:**
   `$CFG->dboptions['readonly']['exclude_tables'] = ['interactivevideo_completion',
   'interactivevideo_log', 'interactivevideo_items'];` (nomes sem prefixo; a chave é a mesma em 4.5 e
   5.2). Custo honesto: `can_use_readonly()` recusa a réplica se **qualquer** tabela citada estiver na
   lista, então as queries de relatório voltam ao primário junto com `interactivevideo_completion`.

   **Correção no código, parcialmente feita em `171b406`.** `interactivevideo_util::read_from_primary()`
   detecta o **método**, não a versão — `mark_tables_for_primary()` existe só na 5.2, vive no *driver*
   (logo só aparece com o trait de réplica em uso) e detectar sobrevive a um backport. Sem ele, envolve
   numa transação, porque `can_use_readonly()` devolve false com transação aberta; e só paga isso onde
   há réplica configurada, já que a chamada da 5.2 se auto-anula sem réplica. As duas legs do CI
   exercitam ramos diferentes do mesmo helper.

   **Fixados:** as duas leituras de `get_or_create_completion` (fim das duplicatas mintadas sob o
   lock, inclusive as que o reconciler causava por essa via), a releitura volátil de
   `set_userprogress_cache` (fim do envenenamento do cache compartilhado) e o lookup de replace do
   `save_log` (fim das linhas de retomada duplicadas).

   **Completado em `07fc1b0`:** `get_cached_items` e `get_completion_inputs` — as duas piores por
   *publicarem* o que leem (cache sem TTL num caso, percentual gravado no outro); a rederivação do
   core depois do `grade_update`, resolvida re-carimbando as tabelas imediatamente antes do
   `update_state()`, porque o core não aceita closure e o pin da escrita já expirou àquela altura; e o
   reconciler, que agora **recusa** rodar quando não consegue confiar na leitura, em vez de reparar a
   partir dela.

   **Armadilha que eu errei primeiro:** o pin dura ~1 s (`replicalatency`), então armá-lo uma vez no
   topo de um run de minutos não faz nada. Ele é re-armado antes de cada leitura decisiva; a checagem
   no topo pergunta só se este branch *consegue* fixar.

   ~~**Fica de fora, por natureza:** o core rederiva conclusão dessas tabelas fora do save também, no
   ritmo dele, e nenhum plugin alcança isso. Por isso o `exclude_tables` continua recomendado — e em
   4.5/5.1 é a única defesa possível, já que ali não há como preferir o primário sem ser dono do
   statement.~~ **Corrigido em 2026-08-16 (branch `perf/replica-read-ownership`): o parágrafo acima
   estava errado.** Os statements que a rederivação do core executa são do próprio plugin —
   `custom_completion::get_state()` — e agora a derivação inteira passa por `read_from_primary()` em
   todos os branches (transação no 4.5/5.1, pin no 5.2, rearmado antes de cada leitura decisiva,
   inclusive para o dispatch aos subplugins). Na mesma branch a cauda de leituras decisivas foi
   roteada (os dois RMWs de professor, os deletes condicionais incluindo as duas listas de erasure
   do privacy provider, o fallback sem lock do `save_log`, os payloads de copy/import e o filtro do
   bulk delete), e os `update_state` restantes carimbam `course_modules_completion` como o save path
   já fazia. Com isso o README rebaixou o `exclude_tables` a último recurso; o que ainda o justifica
   são os content types pagos (statements próprios, fora do alcance daqui). O reconciler — que
   recusava rodar com réplica em 4.5/5.1, inclusive no item 7 acima — agora roteia cada leitura
   decisiva por `read_from_primary()` e roda em qualquer branch; a recusa e a mensagem de ABORT não
   existem mais.
   `interactivevideo_card_progress` segue sem pin de propósito: é leitura de exibição, não cacheia,
   e se corrige no próximo carregamento.

   **Consequência imediata para a task de `2fa2e16`:** enquanto as tabelas não estiverem excluídas,
   **ela não deve ficar habilitada num cluster com réplica** — ela fabrica exatamente as duplicatas que
   existe para juntar. Registrado no README.

5. **Os dois orçamentos de lock andam juntos e são um par.** `SAVE_LOCK_TIMEOUT` (servidor) tem de
   ficar abaixo do `timeout` do `$.ajax` em `amd/src/type/base.js` (cliente). Mexer num sem o outro
   reabre a colisão original; há teste que falha nos dois sentidos, inclusive quando o bundle não foi
   reconstruído.
6. **`$CFG->enable_read_only_sessions`** só é necessário para a metade estrutural do item 2.1 — o
   `write_close()` que já está em `ca92f61` funciona em qualquer handler, sem opt-in.
7. **O reconciler agora roda de madrugada por conta própria** (`db/tasks.php`, hora 3, minuto
   aleatório por site). A task passa `promotefromlogs = false`, então ela faz **o dedupe e a
   reparação baseada em evidência** (o dedupe saiu em 2026122303: com o índice único não há mais o que unir) — o id que voltou a `completeditems` porque o detalhe dele
   sobreviveu — e **não** promove linha de log sem detalhe, que é onde os content types guardam
   rascunho. Backdating de timestamp também fica de fora. Quem quiser qualquer um dos dois usa o CLI,
   que continua existindo com as flags. Se o site preferir não reparar sozinho, é só desabilitar a
   task na administração; a decisão de habilitá-la por padrão é porque o defeito descrito em 1.5 é
   literalmente "ninguém lembra do CLI".

   **Ver item 4:** num cluster com réplica ela não fabrica mais duplicatas — na 5.2 fixa as leituras e
   roda; nas anteriores **recusa** rodar e diz por quê no log do cron, em vez de reparar a partir de
   uma leitura que não pode confiar.

## Parte 3 — Plano priorizado

### P0 — Correção de dados (fecha o sintoma de sobrescrita)
1. Write-back magro nos 3 escritores com lock + saneamento do cache (`COMPLETION_COLUMNS` sem
   `lastviewed`/`timeended`, ou releitura antes do set) — itens 1.1/1.2.
2. Lock nos caminhos de deleção (delete_progress_by_id/ids, reset, privacy) — item 1.3.
3. `save_log`: completionid server-side + lock + chave alinhada; guard no reconciler para não
   promover rascunho H5P a conclusão — item 1.4 (o guard vem **antes** de agendar o reconciler).
4. Bug do `lockheld=true` incondicional em `get_progress` — item 1.5.
5. `grade_update` idempotente (recomputar do banco) — item 1.6. Feito em 2026-12-23 (versão 2026122300), com um lock
   próprio: `\mod_interactivevideo\local\learner_results`.

### P1 — Capacidade (baixo risco, alto retorno; ordem por ganho/esforço)
1. `write_close()` no `ajax.php` (2.1a) — 1 linha por efeito, ataca o enfileiramento direto.
2. Embutir payloads do init no `view.php` (2.2) — corta ~3 bootstraps/view.
3. Cache MUC + `CURLOPT_TIMEOUT` em `get_from_url` (2.3).
4. Invalidação server-side de `iv_items_by_cmid` via helper único (2.7) e, na sequência,
   `get_completion_items` via cache + consolidação de queries do save (2.4, 2.5).
5. Timeout do lock de leitura em `get_progress` → 0–1 s; lock do save → 2–3 s; timeout do
   cliente → 30 s (1.7, 2.6).
6. Fix `=== false` nos 4 leitores do cache de itens (2.8); guard do `update_videotime` no cliente
   (2.9); `$sort`→`$fields` no displayinline (2.10).

### P2 — Estrutural
1. Migração do hot path para external functions com `readonlysession` + batching (2.12) —
   substitui 2.1b e parte de 2.2 de forma permanente.
2. Scheduled task para o dedupe do reconciler (1.5) — somente após o guard de 1.4.
3. Nota de deployment: store MUC compartilhado, pooling de sessão no PgBouncer, confirmação do
   lock factory (2.13).
4. Fusão save_progress+save_log e feedback pré-formatado no fragment (2.11).

### Confrontos principais (decisões que pedem posição do mantenedor)
- **Embutir no view.php vs. endpoint único `init_data` vs. external functions batched:** embutir é
  o maior ganho imediato e usa padrão já existente; external functions é o destino correto e
  aposenta o problema de sessão — dá para fazer o embed agora e migrar depois sem retrabalho no
  servidor (os mesmos helpers servem os dois).
- **Lock nos endpoints quentes vs. write-back magro:** o write-back magro vence — remove a corrida
  sem adicionar custo ao caminho mais frequente. O lock nos endpoints só se torna necessário se um
  dia `lastviewed`/`timeended` voltarem a ser servidos do cache.
- **Cache em `get_completion_items` vs. validação autoritativa:** seguro **depois** de 2.7, porque
  o aluno só alterna ids que o player recebeu — e o player recebe do mesmo cache; staleness não
  rejeita item novo legítimo (o cache só é repopulado do banco) e aceitar um id deletado segundos
  antes é inofensivo (o `array_intersect` do cálculo de percentual já o ignora).
- **Mover grade/conclusão para task assíncrona?** Não recomendado: o aluno precisa do feedback
  imediato de conclusão, e com 2.4+2.5 o custo em-request cai a poucos queries; task adhoc
  adicionaria latência de até 60 s e pressão no cron sem ganho proporcional.

---

## Apêndice — contagem de achados por dimensão

| Dimensão | Alta | Média | Baixa |
|---|---|---|---|
| Volume de requisições (cliente) | 2 | 3 | 2 |
| Queries do hot path | 4 | 2 | 2 |
| Corridas residuais | 1 | 4 | 2 |
| Cluster/lock/sessão | 1 | 4 | 2 |
| Coerência de caches | 2 | 3 | 2 |

Nenhum achado do trabalho já entregue no PR #3 foi refutado; todos os itens acima são lacunas
herdadas do upstream ou pontos que o PR #3 não cobria (os dois endpoints sem lock, o save_log, o
reconciler CLI-only e a camada de performance inteira).

---

# Parte 4 — O que mudou desde a base da revisão (`f6778cc..3a6507a`)

23 commits da sessão de segurança entraram depois que o plano foi escrito. Reli os arquivos que o
plano toca (`ajax.php`, `locallib.php`, `lib.php`, `view.php`). **Nenhuma das correções de corrida
(Parte 1) foi resolvida por essas mudanças** — elas são de segurança/autorização, e em dois pontos
tocam exatamente os endpoints que o plano precisa alterar, sem fechar a corrida. Resumo do impacto:

| Mudança (commit) | O que fez | Impacto no plano |
|---|---|---|
| `update_timeended` ganhou guard `cmid==instance` (`ajax.php:508`) | Amarra o registro à instância autorizada | **Não fecha 1.1.** Continua um `set_field` **sem lock**; o clobber de `timeended` por write-back de linha inteira segue aberto. O guard é ortogonal (IDOR, não corrida). |
| 5 eventos para ações destrutivas (`classes/event/*`, `ajax.php`, `locallib.php`) | `interaction_created/updated/deleted`, `progress_deleted`, `xp_overridden` | Resolve o item "nenhum write emite evento" (era P2/baixa). Os eventos disparam **fora** de qualquer lock, após o commit — correto. Ao implementar 1.1/1.3, manter o disparo pós-commit. |
| `quick_edit_field`: `PARAM_ALPHANUMEXT` + allowlist `QUICK_EDIT_ALLOWED_COLUMNS` + checagem de schema (`ajax.php:458`, `locallib.php`) | Fecha a injeção SQL por nome de coluna | Fora do escopo perf/corrida, mas **afeta P1-4**: o allowlist agora é o chokepoint por onde todo `quick_edit_field` passa — bom ponto para pendurar a invalidação de cache (ver 5.4). |
| `fragment_getcontent` removido do `ajax.php`; callback em `lib.php` reescrito | Deriva classe/args da linha (não do `prop`), com `require_login`+`require_capability` | **Novo custo no caminho de render de conteúdo:** o fragment agora faz `resolve_instance_context` + login + capability por render de interação. É segurança necessária. Nota de sessão: esse caminho é `core_get_fragment` (não `ajax.php`), então o `write_close` de P1-1 não o cobre — segue segurando o lock de sessão por render. Custo por interação, menor que os hot paths. |
| `save_defaults` → `save_defaults_for_course($defaults,$courseid)` com `static::` (`locallib.php:1908`) | Move o courseid autorizado para um método novo, delegando via late static binding | **É o template da HARD CONSTRAINT.** Qualquer evolução de assinatura no plano deve seguir este padrão (método novo delegando, nunca alterar assinatura existente). `mod_flexbook` sobrescreve `save_defaults`, e `static::` roteia correto. |
| Token móvel → chave de uso único (`login_with_embed_key`, `view.php:48`) | Substitui o token por chave single-use ligada ao cm | Caminho iframe/mobile. Ortogonal ao plano; só confirma que os fluxos `embed=1`/mobile continuam existindo e **precisam das ações `ajax.php` preservadas** (reforça P1-2: manter as ações vivas). |
| `get_vdocipher` usa `extract_vdocipher_videoid` (match exato) | Fecha o bypass por substring/videoid vazio | Segurança; sem impacto no plano. |
| Novos métodos públicos: `resolve_cm_context`, `extract_vdocipher_videoid`, `save_defaults_for_course`; const `QUICK_EDIT_ALLOWED_COLUMNS` | Adições | Seguras para dependentes (adição não quebra override). Reusar `resolve_cm_context` onde o plano resolve cm por `course_modules.id`. |

**Conclusão da Parte 4:** o plano segue válido e nenhuma prioridade muda de posição. Os dois pontos
que a nova sessão tocou nos endpoints quentes (`update_timeended` com guard, eventos) **não**
substituem a correção de corrida 1.1 — ao contrário, o write-back magro (P0-1) agora tem de conviver
com o guard e com o disparo de evento, ambos compatíveis. Um item do plano (eventos em writes)
já está entregue e sai da lista.

---

# Parte 5 — Compatibilidade com os plugins dependentes

Auditei os 15 `local_iv*` e `mod_flexbook` (7 agentes, perfil por plugin: métodos herdados, ações
`ajax.php` chamadas, escritas diretas nas tabelas do mod, uso de `save_log`, uso de `$SESSION`).
O objetivo, pedido explicitamente: **a solução não pode impactar o uso dos plugins**. Classifiquei
cada item do plano em (A) seguro como está, (B) revisado para não impactar, (C) impacto inevitável →
documentar. **Só um item era (C) — o índice UNIQUE — e foi convertido para (B) removendo-o.**

## 5.0 Como os dependentes se conectam (o que restringe o plano)

- **14 content types** estendem `\ivplugin_richtext\main` e/ou `\mod_interactivevideo\form\base_form`,
  e o AMD deles estende `mod_interactivevideo/type/base`. Herdam `toggleCompletion` (→ `save_progress`)
  e `getLogs` (→ `get_logs_by_userids`). **Nenhum** chama `get_items`/`get_progress`/
  `get_all_contenttypes` diretamente — consomem `this.annotations` que o `viewannotation.js` popula.
  Logo **P1-2 (embutir no view.php) é transparente para todos eles.**
- **Vários escrevem `interactivevideo_log` por fora do `save_log` do mod**, com endpoints próprios:
  `local_ivquiz` (`/local/ivquiz/ajax.php`), `local_ivform`/`local_ivpoll`/`local_ivreaction`/
  `local_ivanalytics` (external functions próprias). Esses **não passam** pelo lock nem pelo
  `save_log` do mod — as correções mod-side não os alcançam.
- **`mod_flexbook` bifurcou tudo:** `class util extends \interactivevideo_util` sobrescreve **18
  métodos**, cada um uma **cópia completa** operando nas tabelas `flexbook_*` (zero `parent::`/
  `static::`). Não usa `get_completion_lock`, `userprogress`, nem toca as tabelas do mod. Consequência
  central: **P0-1..P0-4 e todo o trabalho de lock do PR #3 NÃO chegam ao flexbook** — ele carrega as
  corridas pré-PR#3 nas próprias tabelas. Isso é handoff para o dev do flexbook, não algo que
  corrigimos aqui.

## 5.1 HARD CONSTRAINT — confirmada e não-negociável

18 métodos públicos de `interactivevideo_util` são override em flexbook; 14 `local_iv*` estendem
`base_form`/`richtext main`. **Qualquer mudança de assinatura de método público é fatal no load da
classe dependente** (`Declaration must be compatible`), derrubando a árvore de settings do site
inteiro. Todas as mudanças do plano são **de corpo, não de assinatura** — verificado item a item
abaixo. Onde o plano precisava passar um dado novo (ex.: `$cm` já resolvido para `save_progress`),
**usar o padrão `save_defaults_for_course`**: método novo que delega via `static::`, nunca um
parâmetro novo no método existente. Deltas legais já existentes a preservar: `get_progress` do
flexbook tem opcionais extras `($cmid,$userid,$courseid=null,$preview=false)` e `copy_item` tem
`$timestamp` opcional — o mod não pode anexar parâmetro conflitante a esses.

## 5.2 [REVISÃO CRÍTICA] P0-3 — retirar o índice UNIQUE; manter chave + lock + completionid server-side

**O índice UNIQUE `interactivevideo_log(userid, annotationid, completionid)` do plano é inviável e
foi removido.** Ele quebraria, no mínimo, cinco plugins — um deles fatalmente já no upgrade:

- **`local_ivreaction`** grava **muitas linhas** por `(userid, annotationid, completionid)` **por
  design** (uma por comentário/resposta/nota na única anotação de reação). A criação do índice
  **falha no upgrade** com dados existentes, e depois todo segundo comentário lança
  `dml_write_exception`. Quebra postar comentário.
- **`local_ivanalytics`** em modo avançado insere **uma linha por sessão de visualização** com o
  mesmo trio — o relatório de heatmap-por-data depende dessa multiplicidade. Índice quebra.
- **`local_ivquiz`** dispara `save_attempt_data` (endpoint próprio) e `save_progress` **em paralelo**
  (`Promise.all`) no submit — insert duplicado vira falha dura sob o índice, no meio do submit.
- **`local_ivform`** e **`local_ivpoll`** inserem log sem dedup nas WS próprias; primeiro voto/submit
  concorrente colide sob o índice, e o `await` no cliente não tem `.catch` — botão morto.

**Revisão do P0-3 (o que fica):** o alvo real do achado 1.4 é a corrida do `save_log` do mod e o
`completionid` vindo do cliente. Então:
1. **Não criar índice UNIQUE.** A unicidade não é verdadeira no domínio (reação/analytics).
2. **Manter a chave natural atual do `save_log`** `(userid, annotationid)` para `replace=1`. Mudá-la
   para incluir `completionid` **quebraria o resume** de `local_ivh5pupload` e `local_ivpdfviewer`,
   que gravam estado de rascunho antes de existir linha de completion (completionid 0) e releem
   `logs[0]` — com a chave nova, rascunho pré e save pós viram linhas distintas. **Manter a chave
   e a ordenação `timecreated DESC`.**
3. **Adicionar o lock** `get_completion_lock($instanceid,$userid)` em volta do check-then-insert do
   `save_log` (corpo, não assinatura — seguro para flexbook, que tem cópia própria).
4. **Resolver o valor da coluna `completionid` server-side** (via `get_or_create_completion`), sem
   confiar no valor do payload — isso conserta a coluna sem mudar a chave de replace.

Isso fecha a corrida do caminho que passa pelo `save_log` do mod (contentbank, h5pupload, pdfviewer)
**sem** tocar nos plugins que gravam log por fora. Para esses (ivquiz/ivform/ivpoll/ivreaction/
ivanalytics) a serialização vira **handoff**: eles devem tomar `interactivevideo_util::get_completion_lock`
(que já é público) nos endpoints deles. Documentado em 5.7.

## 5.3 [REVISÃO] P0-4 — o guard do reconciler precisa de um discriminador mais forte que `char1`

O achado 1.4 já apontava a inflação de XP. A auditoria dá os **produtores concretos** e mostra que um
guard só por `char1` não basta:

- Linhas de **rascunho de estado** em item gradável: `h5pupload` (estado H5P), `pdfviewer` (página),
  `analytics` (watch-state), `quiz` (tentativa com `text1` vazio). A anotação **é** gradável, mas a
  linha não é uma resposta concluída.
- Linhas de **conteúdo social** em item **não-gradável**: `reaction` (comentários). A anotação nem
  conta para completion.
- Linhas que **são** conclusões legítimas e **devem** continuar sendo promovidas: `form` (submissão),
  `poll` (voto).

**Discriminador recomendado (dois predicados, ambos necessários):**
1. **Só promover `annotationid` presente em `get_completion_items($cmid)`** — exclui de uma vez
   `reaction` (não-gradável) e qualquer tipo futuro não-gradável. Um único predicado, robusto.
2. **Entre os gradáveis, distinguir rascunho de resposta concluída.** Não tratar "existe linha de log"
   como "item concluído": a evidência de conclusão é a linha escrita pelo `save_progress`
   (completionid = id do registro, `text1` do details), não o rascunho. Para os tipos de estado
   (`h5pupload`/`pdfviewer`/`analytics`/`quiz`-rascunho) o marcador é o conteúdo da linha, não só o
   `char1`.

**Sequenciamento:** o guard do reconciler (P0-4) tem de entrar **antes** de agendar o reconciler como
task (item P2 do plano) — hoje ele é CLI-only, então roda só manualmente; agendá-lo sem o guard
inflaria conclusões/notas em massa para todos com estado H5P/analytics salvo. Mutation-test o guard
contra uma linha de cada produtor acima.

## 5.4 [REVISÃO] P1-4 — o helper de invalidação não pode morar só no `base_form`

O plano dizia "toda escrita server-side em `interactivevideo_items` invalida via um helper", assumindo
o hook em `base_form::process_dynamic_submission`. **Isso não cobre a maioria das escritas de item**,
porque os content types divergem:

- **Sobrescrevem `process_dynamic_submission` sem chamar `parent`:** `ivquiz` (via `helper.php`),
  `ivquestion`, `ivpoll`, `ivcourseactivity`, `ivanalytics`. Hook no `base_form` **nunca dispara**.
- **`set_field` direto após o parent:** `ivhtmlviewer`, `ivpdfviewer`, `ivofficeviewer` limpam
  `iframeurl` — o parent atualiza (e invalidaria), o `set_field` seguinte **diverge o cache de novo**.
- **Escrevem item por WS própria:** `ivannotation` (`add`), `ivanalytics` (`add`/`ivmform`),
  `ivreaction` (`ivmform`, item auto-adicionado no `add_instance`).

**Revisão do P1-4:**
1. **Helper público novo** `interactivevideo_util::invalidate_items_cache($instanceid)` (assinatura
   nova em método novo — seguro). O mod chama em **todos** os seus caminhos de escrita: `quick_edit_field`
   (no chokepoint do allowlist), `base_form`, `copy_item`, `delete_item`, `import_annotations`, e o
   `save_defaults`/reset relevantes.
2. **Manter a invalidação client-side atual** (`update_ivitems_cache` disparada pelo editor JS em
   `annotationupdated`) **como rede de segurança** para os plugins que escrevem por fora, até que eles
   adotem o helper. Não remover essa chamada no âmbito desta solução — removê-la é o que exporia os
   plugins. (Note: `interactivevideo_util::update_ivitems_cache()` hoje é **código morto** — nem a ação
   AJAX homônima o chama; ele é justamente o helper que os caminhos server-side deveriam usar.)
3. **Consequência para C6/C24 (reusar o cache em `get_completion_items`):** só é seguro reusar o cache
   **com um fallback autoritativo**. Como plugins de terceiros podem adicionar item sem invalidar, um
   item recém-criado pode faltar no cache stale → `save_progress` rejeitaria o toggle como "unknown or
   non-gradable interaction id" e o aluno não completaria a interação nova. **Fix:** se o id alternado
   não estiver no conjunto cacheado, fazer **uma releitura autoritativa do banco antes de rejeitar**.
   Isso mantém o ganho de performance no caminho quente (99% cache hit) sem exigir que todos os
   plugins sejam corrigidos primeiro.

## 5.5 Itens do plano seguros como estão (nenhuma mudança nos plugins)

- **P0-1 (write-back magro)** — muda o corpo de `save_progress`/`delete_completion_data`/
  `override_completion_xp`. Assinatura intacta → seguro para flexbook. Os plugins não escrevem
  `interactivevideo_completion` por esses métodos (exceto `ivreaction`/`ivanalytics`, que escrevem
  `completiondetails` por fora — handoff em 5.7).
- **P0-2 (lock nas deleções)** — corpo de `delete_progress_by_id/_by_ids` + reset + privacy. Seguro.
  Expõe a necessidade de `ivreaction`/`ivanalytics` tomarem o mesmo lock (handoff).
- **P1-1 (`write_close` no `ajax.php`)** — nenhum plugin escreve `$SESSION` alcançável pelas ações do
  `ajax.php` do mod (auditado). `ivanalytics` escreve `$SESSION`, mas pela WS própria dele, não pelo
  `ajax.php`. Seguro. Os endpoints próprios dos plugins deveriam fazer o mesmo (handoff).
- **P1-2 (embutir payloads no view.php)** — transparente (content types não chamam os três actions).
  **Manter as ações vivas** para `embed=1` (o relatório do `ivanalytics` embute `view.php?embed=1`) e
  mobile. Flexbook já faz P1-2 por conta própria.
- **P1-3 (cache + timeout em `get_from_url`)** — caminho de player do mod; nenhum plugin o chama.
  Seguro.
- **P1-5 (orçamentos de lock/timeout)** — client 10s→30s no `base.js` do mod; content types herdam.
  O `completion-keepalive.js` do `ivquiz` monta `fetch` keepalive próprio — não afetado. Seguro.
- **P1-6 (`overallcomplete` via `get_data`)** — `ivquiz` (`completeexitquiz`) e `ivanalytics`
  (`watchedpercentage`/`requiredsegments`) registram regras custom que leem estado. O valor tem de
  ser lido **após** o commit e o `update_state`. Coordenação, não quebra. Documentado.
- **P2 (external functions + batching)** — mantém `ajax.php` para compatibilidade; content types
  seguem herdando `base.js`. Flexbook já usa WS próprias. Seguro.

## 5.6 mod_flexbook — recebe zero das correções (bifurcação); handoff completo

Flexbook não usa lock, não usa `userprogress`, e cada um dos 18 overrides é cópia própria nas tabelas
`flexbook_*`. **Ele carrega, nas próprias tabelas, exatamente as corridas que o PR #3 corrigiu no mod
e as que este plano corrige:** `save_progress` (cópia pré-PR#3, sem lock, write-back de linha inteira,
xp/grade confiando no cliente), `get_progress` (check-then-insert duplicando linha), `save_log`
(check-then-write sem lock), `delete_*` (sem lock). Nada que fizermos no mod o alcança, e nada que
fizermos o quebra (assinaturas preservadas). **Handoff:** o dev do flexbook deve reaplicar P0-1..P0-4
e o lock do PR#3 nas tabelas dele — o corpo pós-PR#3 do mod serve de template. A auditoria também
achou, no flexbook, a mesma injeção SQL por nome de coluna (a versão `quick_edit` dele ainda é
`PARAM_TEXT` + coluna direta) e uma família de IDOR nas WS — itens de segurança, fora do escopo perf,
mas registrados abaixo porque saem no mesmo handoff.

## 5.7 Handoff para os desenvolvedores dos plugins (o que "poderia ser melhorado")

Itens que **não** implementamos no mod (para não impactar os plugins) mas que os plugins deveriam
corrigir. Ordenado por severidade. `get_completion_lock`, `resolve_instance_context` e o novo
`invalidate_items_cache` são públicos — os plugins podem chamá-los.

**Corridas / integridade (todos os que escrevem log/completion por fora):**
- `local_ivquiz`: `save_attempt_data` é check-then-insert sem lock; `persistQuizSubmit` dispara
  `save_attempt_data` e `save_progress` em `Promise.all` (devem ser sequenciais — a sessão já os
  serializa, o paralelo só cria a corrida); resolver `completionid` server-side; `write_close` no
  `/local/ivquiz/ajax.php`.
  **Novo (2026-08-15), achado ao implementar P1-5:** `completion-keepalive.js:127` chama
  `postFormKeepalive` (`attempt-store.js:56-73`), que é `void fetch(url, {keepalive: true})` — posta
  `save_progress` no `ajax.php` do mod na saída da página, **sem `.then`, sem tratamento de erro e sem
  ler a resposta**. Um `locktimeout` ali é invisível: a string localizada nunca renderiza e o toggle
  nunca é revertido. Isso já era verdade com o orçamento de 10 s — a falha sempre foi inobservável
  nesse caminho, e o P1-5 não a piora materialmente (solta o worker mais cedo, o que sob contenção
  drena a fila) — mas é o único caller de `save_progress` no ecossistema que não pode contar ao aluno
  que o save falhou. Precisa de handler de resposta e retry, do lado do `ivquiz`.
- `local_ivform`, `local_ivpoll`: insert de log incondicional sem dedup e sem lock (double-click/2
  abas duplicam); tomar o lock do mod e resolver `completionid` server-side; `.catch` no `await` do
  voto/submit e desabilitar o botão em voo.
- `local_ivreaction`: `update_completion` faz RMW sem lock de `completiondetails` — corrida direta com
  `save_progress`; tomar `get_completion_lock`. Vários IDOR graves nas WS (`update_field` seta qualquer
  coluna de qualquer log; `delete_comment`/`edit_comment` sem checagem de dono; `update_completion`
  confia `completionid` do cliente). Bug de copy-paste: `lib.php` retorna `'name' => 'scorm'`.
- `local_ivanalytics`: as 4 external functions só fazem `require_login` — sem `validate_context` nem
  capability, confiando `userid`/`cmid`/`contextid` do cliente (escrita de log/completion/itens para
  qualquer usuário/curso). RMW sem lock de `completiondetails`. **Repo sem `amd/src`** (só `amd/build`)
  — o fluxo de grunt da frota não roda; restaurar as fontes.
- Todos os acima escrevem `completionid` da coluna a partir do cliente — resolver server-side para o
  reconciler corrigido não reverter.

**Cache (P1-4) — adotar `invalidate_items_cache` após escrita de item:**
- `ivquiz`, `ivquestion`, `ivpoll`, `ivcourseactivity`, `ivanalytics`: chamam `process_dynamic_submission`
  sem `parent` **ou** escrevem item por WS — devem chamar o helper após cada escrita.
- `ivhtmlviewer`, `ivpdfviewer`, `ivofficeviewer`: o `set_field('iframeurl','')` após o parent
  desalinha o cache — rotear pelo helper (ou deixar o parent carregar `iframeurl` e sumir com o
  segundo write).
- `ivannotation`, `ivinlineannotation`: só escrevem via `quick_edit_field` do mod — cobertos
  automaticamente **se** o mod instrumentar `quick_edit_field` (é o item 1 do P1-4 revisado).

**Autorização em dynamic forms (regra já registrada na memória da frota):**
- `ivannotation`, `ivinlineannotation`, `ivform`, `ivreaction`: os `dynamic_form` de item pegam
  `contextid` do cliente e checam `:addinstance`/`:view` no contexto suprido em vez de derivar do
  objeto e exigir `:edit`. `ivform` tem IDOR de leitura de submissão de outro usuário
  (`local_ivform_get_log` sem `require_login`/capability) e exfiltração de anexos.

**Performance (secundário):**
- `ivquestion`/`ivpoll`/`ivh5pupload`: o `setTimeout` de 1–1.5s antes do `toggleCompletion` é janela de
  perda de conclusão — disparar imediato/await.
- `ivh5pupload`: `H5PIntegration.saveFreq = 1` faz o core H5P postar estado a cada segundo por
  interação aberta — amplificador de requisições (para endpoints do core H5P, não do mod).
- `ivcourseactivity`: `get_info` chamado até 3× por render sem cache; MUC curto por `(cmid,userid)`.
- `ivpoll`: `get_results` no caminho quente do player sem cache.
- `ivanalytics`: `get_all` devolve arrays por-segundo de todos os usuários num payload; agregar
  server-side.

**mod_flexbook (módulo irmão):** reaplicar P0-1..P0-4 + lock do PR#3 nas tabelas `flexbook_*`; fechar
a injeção SQL em `quick_edit` (coluna direta, `PARAM_TEXT`); família de IDOR nas WS
(`save_progress` com `uid` livre, `delete_own_completion_data` sem checar dono, edits cross-course);
`flexbook_output_fragment_getcontent` instancia classe do `prop` do cliente (mesma classe do buraco
que o PR#4 fechou no mod); `view.php:127` chama `get_items($cm->instance)` e mistura chave de cache
por `instance` vs `cm->id` — corrigir para não servir itens da atividade errada.

## 5.8 Plano revisado — o que muda na Parte 3

- **P0-3 reescrito:** sem índice UNIQUE; `save_log` mantém chave e ordenação, ganha lock e resolve
  `completionid` server-side. (Fecha a corrida do caminho mod-side sem tocar h5p/pdf resume nem os
  plugins que gravam log por fora.)
- **P0-4 reforçado:** guard = "id ∈ `get_completion_items`" **e** "linha é resposta, não rascunho";
  entra **antes** de agendar o reconciler.
- **P1-4 reescrito:** helper público `invalidate_items_cache`, chamado em todos os caminhos mod-side;
  invalidação client-side mantida como rede de segurança; `get_completion_items` com fallback de
  releitura autoritativa antes de rejeitar um id ausente do cache.
- **Novos pré-requisitos de execução:** grep `~/dev/moodle-local_iv*` e `~/dev/moodle-mod_flexbook`
  antes de tocar qualquer método público (a frota não os carrega no CI); usar o padrão
  `save_defaults_for_course` para qualquer necessidade de passar dado novo.
- **Sai da lista:** "nenhum write emite evento" — já entregue (5 eventos).
- **Handoff documentado (5.7):** o que os plugins e o flexbook devem corrigir por conta própria, já
  que corrigi-los daqui os impactaria e a serialização/cache deles vive nos endpoints próprios.
