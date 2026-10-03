# Plano de PRs para o upstream — mod_interactivevideo

Data: 2026-08-16. Base do fork: upstream `9dba837` (release 1.9.4). Head: `d10b594` (main).
Delta: ~110 commits sem merge, 15.751 inserções, 106 arquivos.

Método: inventário de 58 unidades de mudança (agrupadas **por defeito**, não por commit), classificação
por categoria/severidade, mapeamento de dependências entre helpers compartilhados, análise de contrato
com os plugins companheiros, e duas verificações adversariais — uma delas **testando a extração de
verdade** num worktree em `9dba837`. Fora deste arquivo: `~/dev/SECURITY-AUDIT-*.md` (os achados) e
`RACE-PERF-REVIEW.md` no repo (a frente de corrida/performance).

---

## 1. As quatro decisões que mudam o plano óbvio

### 1.1 A ordem de divulgação vem antes da ordem técnica

**Onze dos vinte e cinco PRs são divulgação de 0-day** contra um plugin publicado no diretório oficial.
Abrir publicamente o PR da injeção de SQL é publicar um exploit funcional contra todas as instalações
que rodam 1.9.4 — e a correção só existe no PR que está sendo aberto.

**Decisão:** a via pública **não** começa pela segurança.

- **Canal privado primeiro** (já em curso: o e-mail + acesso de colaborador aos forks privados).
  Notificar em paralelo `security@moodle.org` / equipe de Plugins — vulnerabilidade em plugin do
  diretório é processo de coordenação deles, não só do autor. Ideal: pedir a ele um canal que ele
  controle — GitHub Security Advisory em rascunho no repo dele (só ele pode abrir), ou repo privado.
- **PRs públicos abrem com os itens não-sensíveis**: PR 1, 6, 5, 7 (bug funcional, defeitos de cliente,
  índices). Compram a mesma credibilidade e não divulgam nada.
- Cada PR de segurança só vira público **depois** que ele decidir como quer tratá-lo (release coordenado,
  advisory, ou merge direto se ele avaliar que o risco de exposição já passou).

### 1.2 O piso de compatibilidade é o bloqueio técnico maior — e é do fork inteiro

Medido, não inferido:

| | Piso declarado | Legs de CI | `requires` |
|---|---|---|---|
| **Upstream 1.9.4** | `supported = [400, 502]` | **8**: 4.01, 4.02, 4.03, 4.04, 4.05, 5.00, 5.01, 5.02 | `2021112800` (Moodle 4.0) |
| **Nosso fork** | `supported = [405, 502]` | 4 (convenção da frota) | idem |

Consequência: **todo código do fork foi verificado a partir do 4.05 apenas.** No piso dele, quatro legs
que nunca rodamos. E há uma violação concreta: **`core_external\` só existe a partir do Moodle 4.2**, e
o fork migrou 5 arquivos de produção para ele (`classes/external/get_interaction_content.php`,
`get_plugins_catalog.php`, `plugins/skipsegment/.../add_skip.php`, `plugins/contentbank/.../getitem.php`,
`getitems.php`). O upstream usa a forma legada — `use external_api;` + `require_once($CFG->libdir .
'/externallib.php')` — que funciona de 4.0 a 5.2.

Por que migramos: `lib/externallib.php` abre com `require_phpunit_isolation()`, então exigi-lo torna a
classe **impossível de testar** sob PHPUnit (era por isso que nenhuma das quatro tinha teste).

**Decisão:** a correção de segurança não pode ficar hostage de um debate de piso.

- O PR de segurança dos web services (11) vai escrito **na forma legada**, instalando e passando CI de
  4.00 a 5.02, sem mexer no piso e sem os testes que dependem de `core_external`.
- A migração `core_external` + a subida de piso vira **um PR separado e claramente rotulado**, de
  compatibilidade, que ele aceita ou recusa sem afetar nada de segurança.
- `$plugin->supported = [405, 502]` **nunca** viaja num PR. É convenção da frota, não decisão dele.
- **Cada PR precisa de uma passada de CI no 4.01**, não no 4.05. Isso é trabalho novo, não coberto pelo
  que já validamos.

Nota de crédito: o próprio upstream tem o mesmo tipo de problema hoje — `use core\exception\moodle_exception`
no `lib.php` (namespace que só chega no 4.5) torna os sete `throw` daquele arquivo um *class-not-found*
fatal em 4.01–4.04. É exatamente o PR 1, e é por isso que ele é o primeiro: conserta um fatal nos
branches que ele declara suportar, em cinco linhas.

### 1.3 O PR de fundação precisa ser puramente aditivo

Treze PRs dependem dos helpers de resolução de contexto (`resolve_instance_context`,
`resolve_cm_context`, `resolve_completion_context`, `require_user_access` — 55 usos somados). Se o
primeiro PR que os introduz **também** reescreve cinco endpoints, ele é simultaneamente o mais
importante e o mais discutível da série: pede que ele aceite que o `contextid` que ele retrofittou em
`751a31e` nunca foi autoridade. Um argumento ali travava tudo atrás.

**Decisão:** dividir em **8a** e **8b**.

- **8a — aditivo puro:** adiciona os quatro helpers a `interactivevideo_util` com seus testes unitários
  e **zero mudança de call site**. Nada se comporta diferente; não há o que discutir; desbloqueia os 13
  PRs no instante em que faz merge.
- **8b:** reescreve os cinco endpoints de progresso para usá-los. É onde a discussão acontece, e ela
  fica contida.

### 1.4 Não fazer cherry-pick da maioria; e o monolito de teste precisa ser fatiado

A verificação por extração real provou que a receita de cherry-pick **não executa**:

- Os quatro commits fundadores (`6afcbf9`, `c4407cb`, `000b844`, `cef5714`) corrigem de cinco a dez
  coisas não relacionadas cada um; `cef5714`, `66fdbcd`, `b6054d4`, `b833d00`, `0c52a3b` são reparos das
  nossas próprias primeiras tentativas.
- O primeiro pick conflita num bundle `amd/build` rastreado, e como `-n` deixa o índice *unmerged*,
  **todo pick seguinte falha em cascata** — e um `git commit` carregaria as entradas conflitadas
  silenciosamente.
- **O upstream não tem diretório `tests/` nenhum.** Nenhum hunk de teste aplica; arquivos de teste têm
  de ser levados com `git checkout <sha> -- tests/<arquivo>`.
- `tests/save_progress_test.php` tem **2.153 linhas** e estava listado como portador de teste de **nove**
  PRs diferentes. Insustentável.

**Decisão:** modo padrão é **re-autorar por PR a partir do estado final**, arquivo por arquivo
(`git checkout d10b594 -- <arquivo>`, depois remover tudo que não é daquele PR, e ler cada hunk com
`git diff origin/main -- <arquivo>` antes de commitar). Cherry-pick só onde o commit é isolado, com
strip dos arquivos fork-only. Bundles: `git cherry-pick -n <sha> -- amd/src ...` (caminhos de fonte só) e
**um** rebuild de `amd/build` no fim. O monolito de teste é dividido na extração, um arquivo por PR,
nomeado pelo que prova.

---

## 2. As ondas

Sequência pública (não-sensível) em **negrito**; o resto entra conforme o canal privado avançar.

### Onda 1 — autocontido, sem tocar contrato de companheiro

| # | Branch | Cat. | Sev. | Bump |
|---|---|---|---|---|
| **1** | `fix/moodle-exception-global-name` | bug | alta | não |
| 2 | `security/sql-injection-column-and-id-list` | seg | **crítica** | não |
| 3 | `security/learner-log-files-and-erasure` | seg | alta | não |
| 4 | `security/escape-untrusted-output` | seg | alta | **sim** |
| **5** | `fix/client-side-defects` | bug | alta | **sim** |
| **6** | `fix/course-settings-and-course-page-reads` | bug | alta | não |
| **7** | `perf/completion-and-log-composite-indexes` | perf | média | **sim** |

### Onda 2 — fundação (introduz os helpers compartilhados)

| # | Branch | Cat. | Sev. | Bump |
|---|---|---|---|---|
| 8a | `security/context-resolution-helpers` (aditivo puro) | seg | alta | não |
| 8b | `security/derive-context-from-the-object` | seg | alta | não |
| 9 | `security/guarded-outbound-requests` | seg | alta | não |
| 10 | `fix/serialise-completion-writes` | bug | **crítica** | não |
| 11 | `security/subplugin-web-services` (forma legada) | seg | alta | não |
| 12 | `perf/invalidate-items-cache-server-side` | perf | alta | não |

### Onda 3 — depende da fundação

| # | Branch | Cat. | Sev. | Bump |
|---|---|---|---|---|
| 13 | `security/learner-data-endpoint-ownership` | seg | alta | não |
| 14 | `security/authoring-endpoint-context` | seg | alta | não |
| 15 | `security/dynamic-form-authority` | seg | alta | não |
| 16 | `security/mobile-embed-key` | seg | **crítica** | **sim** |
| 17 | `security/import-source-authorisation` | seg | **crítica** | **sim** |
| 18 | `fix/completion-accounting-and-grade` | bug | alta | não |
| 19 | `fix/lock-regime-for-logs-and-deletions` | bug | alta | **sim** |
| 20 | `perf/per-view-request-cost` | perf | alta | **sim** |
| 21 | `fix/destructive-events` | bug | média | não |

### Onda 4 — precisa de decisão dele antes de abrir

| # | Branch | Por quê |
|---|---|---|
| 22 | `perf/userprogress-cache` | Mascara escritas sem lock de 3 companheiros por 1 h de TTL; como `save_progress` recomputa xp daquela coluna dentro do lock, um clobber vira **nota errada armazenada**. Não abrir antes dos 3 patches de uma linha nos companheiros. |
| 23 | `security/interaction-render-authority` | Descarta o filtro client-side de destinos do `local_ivdecision` → aluno consegue *seek* para região que a atividade esconde. **É regressão que o hardening causa**, não bug pré-existente; chamá-la de pré-existente soaria evasivo. |
| 24 | `perf/replica-read-ownership` | Grande, e só faz sentido para quem roda réplica. Melhor depois de 8a/10. |
| 25 | `fix/completion-reconciler` | Adiciona task agendada + CLI. Decisão de produto dele (habilitar por padrão?). |

Adicionalmente **não-PR**: a migração `core_external` + piso 4.2 (item 1.2), como PR de compatibilidade
separado, sem urgência.

---

## 3. Correções que a verificação adversarial impôs (aplicar antes de escrever qualquer PR)

1. **PR 2** fecha só depois de remover **três** símbolos de ondas posteriores: `resolve_item_context`,
   `invalidate_items_cache` e o trigger `interaction_updated`. Com eles fora, foi construído e passou
   `php -l` — verificado.
2. **PR 3 falha como escrito.** Precisa de `read_from_primary` (24), `invalidate_userprogress_cache` (22),
   `get_completion_lock` (10) e a string `locktimeout` (19). Re-autorar **sem lock**: as três closures
   viram `$DB` direto, as duas invalidações saem, `delete_user_data_for_instance()` sem lock/throw.
3. **PR 6 falha em três frentes**: os dois commits ditos "limpos" conflitam, `get_course_settings()`
   chama `read_from_primary` (onda 4) e a cobertura declarada não existe na onda 1. Escrever
   `get_course_settings()` com `$DB->get_record()` cru; o PR 24 adiciona o wrap depois.
4. **PR 5 depende do PR 4** (bundle compartilhado + a asserção de frescor de bundle mora no arquivo de
   teste do 4). Declarar a dependência ou dar-lhe uma asserção mínima própria.
5. **PR 18: a tese do corpo é falsa.** `custom_completion` mantém a própria cópia do filtro; não há
   "um helper servindo os dois". Ou terminar a unificação (`derive_state()` chamando
   `get_completion_items()` + `calculate_completion_percentage()`), ou reescrever o corpo com a verdade.
6. **PR 18: o clamp de XP é política, não bug** — pode mudar notas armazenadas. Commit próprio, com teste
   próprio, e o corpo **abre com a pergunta**: algum content type premia acima do máximo configurado de
   propósito?
7. **PR 16 precisa declarar** que eleva `$CFG->referrerpolicy` no caminho do iframe, sobrepondo a escolha
   do admin quando ela não é uma das três que retêm o path.
8. **PR 20: a justificativa está errada** ("o player roda onde view.php não renderizou — mobile, iframe";
   ambos *são* view.php). Trocar pelas razões honestas: chamadores fora da árvore e JS cacheado durante
   rolling upgrade.
9. **PR 14 herda um item órfão:** o fork **remove a ação `get_content`** do `ajax.php` e nenhum PR
   reivindicava isso. Nomear no corpo, com a evidência de que não há chamador (nem nos 19 content types).
10. **PR 3 precisa da nota de compatibilidade futura:** virou allowlist fechada de 12 file areas num
    plugin cujo modelo de extensão é content type escrevendo nas áreas do pai. "Adicionar um content type
    que escreve área nova significa adicioná-la aqui, ou o download dá 404" — com a enumeração no corpo.
11. **PR 7:** o bloco re-keyed do `db/upgrade.php` vai **depois** do bloco `2026080103` do upstream e o
    savepoint tem de ficar **abaixo** do `version.php` dele (`2026081000`) — inserir antes o torna inerte
    e o gate `savepoints` não pega.
12. **Bumps por componente:** PR 4 precisa de bump em `ivplugin_contentbank` **e** no pai (muda bundle do
    contentbank); PR 11 não precisa de nenhum — o bump cosmético de `skipsegment` no fork não é requisito.
13. **`styles.css` entra na lista de exclusão** (gate de stylelint da frota, sem valor upstream) — strip
    igual a `version.php` e `gha.yml`.
14. **Reverter, não carregar:** a reescrita de fixture que removeu `supports_recursion()`/`extend_lock()`
    dos dois dublês de `lock_factory`.

---

## 4. O que não vai upstream

- `CLAUDE.md` (754 linhas) e `RACE-PERF-REVIEW.md` (938, em português) — **nunca**. Enumeram os achados
  ainda abertos aqui e no upstream e descrevem o plano de divulgação; publicá-los inverte o plano.
- Os ~33 commits puramente de documentação do delta — simplesmente saem da sequência.
- `.gitattributes` — a versão do fork nomeia dois arquivos que não existirão upstream e o comentário dela
  é, em si, vazamento de divulgação.
- `.github/workflows/gha.yml` — o fork **apaga oito legs** (4.01–4.04) por convenção de frota. Um PR não
  pode quebrar a matriz dele em silêncio.
- `version.php` em todo PR: sem bump de `version`, sem mexer em `release`, **sem estreitar `supported`**.
  Onde o PR exige bump (db/, services, caches, AMD), o corpo diz isso e ele bumpa no merge.
- A seção de cluster do README **como está**. Itens 1 (stores MUC compartilhados) e 2 (PgBouncer em
  transaction pooling quebra advisory lock de sessão) têm valor genuíno para o usuário do plugin e podem
  ir como PR de documentação próprio; o resto é interno.
- `CHANGELOG.md` — o fork não adiciona linha por política. Ele espera uma; melhor um append por PR na
  hora do merge, decidido por ele.
- `styles.css`.
- **Achados não corrigidos no fork** (não podem ser PR daqui) → abrir como *issues*: `preview=1` honrado
  antes da capability no `view.php`, group id em confiança no `report.php`, nomes de content bank sem
  escape, `interactions.php` dereferenciando arquivo ausente, `contentid` nunca provado como do curso,
  `manage.php` serializando toda interação do curso na página, e o `interactivevideo_reset_userdata()`
  com `IN ()` vazio.
- **Nota privada, não PR nem issue:** `IV_REGISTRATION_PUBLICKEY` usada como *segredo* do HMAC do servidor
  de licença, commitada em repo GPL público; `registration_client::post_json()` em `curl_init()` cru;
  `admin_setting_ivpurchaseemail::validate()` fazendo chamada remota bloqueante a cada save.
- **Comportamento deliberado a preservar, não tocar:** as exceções de `public` e `posterimage` ao
  `require_login` no serving de arquivos (visualizadores externos e poster da página do curso buscam sem
  sessão).

---

## 5. Mecânica

**1. Fork público novo é obrigatório.** O GitHub cortou a relação de fork quando o repo virou privado
(`parent: null`) e só o Suporte restaura. Nenhuma branch daqui abre PR upstream.

```bash
gh repo fork sokunthearithmakara/moodle-mod_interactivevideo --clone --remote=false
# renomear o diretório para `interactivevideo` se for montado num stack (grunt deriva o componente do nome)
git -C interactivevideo remote add work ~/dev/moodle-mod_interactivevideo
git -C interactivevideo fetch work
```

**2. Branch sempre do upstream, nunca do fork.** `git fetch origin && git checkout -b <branch> origin/main`.
Upstream main ainda está em `9dba837`, mas isso muda — refetch antes de cada branch.

**3. Extração.** Cherry-pick só para commit isolado, com strip:
```bash
git cherry-pick -n <sha> || true
git checkout HEAD -- version.php .github styles.css 2>/dev/null
git rm -q --cached --ignore-unmatch CLAUDE.md RACE-PERF-REVIEW.md .gitattributes
git status   # conferir que não sobrou entrada unmerged antes de commitar
```
Re-autorar (o normal): PRs 2 (parcial), 6, 7, 8, 10, 13, 14, 17, 18, 19, 20, 22, 23, 24, 25.
Arquivos de teste **sempre** por `git checkout <sha> -- tests/<arquivo>`.

**4. Empilhar as dependentes.** Onda 1 sai toda de `origin/main` — abrir 3 ou 4 por vez, não sete. Onda 3
sai da sua mãe da onda 2, com `--base` na branch mãe, e é retargetada quando a mãe faz merge:
```bash
gh pr create --repo sokunthearithmakara/moodle-mod_interactivevideo \
  --base security/context-resolution-helpers --head uaiblaine:security/learner-data-endpoint-ownership
# depois do merge da mãe:
gh pr edit <n> --base main && git rebase --onto origin/main <mãe-antiga> <branch>
```

**5. `amd/build` é a restrição mais apertada.** Onze bundles mudaram e o gate de staleness sha1 **roda**
na CI dele. Nunca copiar bundle do fork (carregam churn de ordenação do terser); rebuildar do src
mesclado, num passo só, no fim de cada PR — e um `tests/generator/lib.php` precisa existir no primeiro PR
que criar `tests/`, ou decidir explicitamente não criar.

**6. Cada PR roda CI no 4.01**, não só no 4.05 (item 1.2).

---

## 6. Riscos

- **25 PRs é muito para um mantenedor.** Se ele pedir menos, estas fusões são honestas e dentro de
  categoria: 13+14, 18+19, 4+5, 20+22 → 21 PRs. Não fundir através de categoria nem através da linha do
  "comportamento deliberado".
- **A ordem importa mais que a contagem.** PRs 1–7 são inarguáveis: duas injeções confirmadas por
  execução, um gap de serving que a própria CHANGELOG 1.8.2 dele especifica, uma erasure medida errada em
  8 de 9 contextos num banco real, e um fatal em branches que ele suporta. Abrir um PR difícil cedo (17,
  23) arrisca travar a série num argumento só.
- **Custo de propriedade dos testes.** Upstream tem **zero** testes; os 19 arquivos (~7.500 linhas) são
  presente e ônus. Por PR, dizer em quais branches cada arquivo **realmente rodou** e quais foram só
  raciocinados; onde não roda no piso dele, `markTestSkipped` guardado por `$CFG->branch` ou segurar o
  teste e oferecer a correção sem ele, dizendo isso.
- **PR 15 eleva a capability do `base_form`** de `:addinstance` para `:edit` para os 18 content types de
  uma vez.
- **Uma única assinatura pública** de `interactivevideo_util` mudou no delta inteiro (verificado
  mecanicamente) — o resto são métodos adicionados, então os overrides do `mod_flexbook` seguem válidos.

---

## 7. Próximo passo concreto

1. Criar o fork público limpo (§5.1) e conferir se `upstream/main` avançou além de `9dba837`.
2. Escrever **PR 1** (cinco linhas, `lib.php`) e abri-lo. Ele valida o canal, o formato e a mecânica de CI
   no 4.01 com risco zero.
3. Em paralelo, no canal privado: entregar o bundle de segurança (o e-mail + acesso já cobrem isso) e
   perguntar como ele quer receber as correções sensíveis.
4. Só então **PR 6, 5, 7** (públicos), e a fundação **8a** logo atrás, porque 13 PRs esperam por ela.
