# Gate de teste manual — mod_interactivevideo

Documento de execução, em português por ser material de trabalho do mantenedor (mesmo critério de
`RACE-PERF-REVIEW.md`; código, comentários e commits continuam em inglês).

**O que este gate é.** Uma verificação de **regressão** nos caminhos legítimos que a matriz de CI não
alcança. Não serve para reprovar as vulnerabilidades — isso está coberto por PHPUnit
(`tests/subplugin_ws_context_test.php`, `tests/dynamic_form_context_test.php`,
`tests/output_escaping_test.php`) e por 12 mutações mortas. Serve para responder a uma pergunta só:
**o que foi endurecido continua a funcionar para quem tem direito?**

**Por que existe.** O `CLAUDE.md` regista que mudanças nestas áreas já passaram por uma matriz
inteiramente verde carregando uma exfiltração de ficheiros entre cursos, quatro caminhos de aluno
partidos e perda silenciosa de conteúdo na importação. Verde aqui significa "compila e não partiu o
que já era testado".

---

## 0. Preparação

### 0.1 Ambiente

Correr em **m502** (a ponta alta) e repetir a Parte A em **m405** (a ponta baixa). São as duas pontas
do `$plugin->supported = [405, 502]`, e é entre elas que o vocabulário Bootstrap e o `bsAffix` dos
tooltips divergem — vários itens abaixo dependem exatamente disso.

```bash
mdl up m502 && mdl up m405
```

Deixar o debug em DEVELOPER (é o padrão dos stacks) e a consola do browser aberta durante todo o
gate. **Qualquer aviso de PHP ou erro de JS conta como falha**, mesmo que o ecrã pareça certo — foi
assim que a metade dos defeitos anteriores se escondeu.

### 0.2 Dados

Criar, em cada stack:

| Item | Nome sugerido | Observação |
|---|---|---|
| Curso A | `Gate A` | onde o ator é **professor editor** |
| Curso B | `Gate B` | onde o ator é **apenas aluno** |
| Utilizador `prof` | | professor editor em A, aluno em B |
| Utilizador `aluno` | | aluno em A |
| Vídeo interativo em A | `IV-A` | fonte URL, qualquer MP4 público |
| Vídeo interativo em B | `IV-B` | idem |
| Item no content bank de A | | um `.h5p` real, não um ficheiro qualquer |

O item do content bank tem de ser um pacote H5P **válido e implantado**, senão
`contenttype_h5p::is_view_allowed()` recusa-o por motivo nenhum a ver com autorização — foi
precisamente essa a armadilha que obrigou os testes a usar `contenttype_testable`.

### 0.3 Linha de base para repor

Tirar um backup rotulado antes de começar, para repetir o gate do zero sem reconstruir os dados:

```bash
mdl backup m502 --label gate-baseline
```

Repor a qualquer momento com:

```bash
mdl restore m502 gate-baseline
```

---

## Parte A — o que este PR mexeu

Executar **antes do merge** se possível; obrigatório antes de qualquer release.

### A.1 Skip segment pela timeline do editor

**Mexeu:** `add_skip` deixou de aceitar o blob do cliente; a linha é construída por allowlist, com
`type`, `hascompletion`, `xp` e as quatro colunas de localização escritas a partir do módulo
resolvido, e o `advanced` normalizado para dez chaves.

**Risco real:** o allowlist ser apertado demais e o segmento nascer sem os tempos ou sem as flags.

1. Como `prof`, abrir `IV-A` → **Interações**.
2. Posicionar a timeline num instante qualquer (ex. `00:00:10`).
3. Adicionar uma interação do tipo **Skip segment**.
4. **Verificar de imediato, sem gravar nada:** o item aparece na lista com um instante de início e um
   de fim, e o fim é maior que o início (o padrão é início + 5s, ou o fim do vídeo se for mais perto).
   - ❌ **Falha** se o fim vier a zero, vazio, ou igual ao início.
5. Abrir o formulário de edição desse segmento. Confirmar que **Forçar antes / depois da conclusão**
   aparecem ambas marcadas.
   - ❌ **Falha** se vierem desmarcadas — significa que o `normalise_advanced` transformou o `null`
     do cliente em `0` em vez de aplicar o padrão do formulário.
6. Gravar o formulário sem alterar nada. Recarregar a página. Os tempos e as flags persistem.
7. Reproduzir o vídeo como `aluno`: ao chegar ao instante de início, o vídeo **salta** para o fim do
   segmento.
   - ❌ **Falha** se não saltar (o `type` não ficou `skipsegment`, ou o cache não foi invalidado).
8. Voltar como `prof` a `IV-A` → **Relatório**. O skip segment **não** aparece como coluna de
   conclusão.
   - ❌ **Falha** se aparecer — `hascompletion` deixou de ser forçado a zero e o denominador de
     conclusão de toda a atividade mudou.

### A.2 Defaults do curso para skip segment

**Mexeu:** a leitura de `interactivevideo_defaults` passou a seguir o curso resolvido em vez do
`courseid` do payload.

1. Como `prof` em A, ir a **Gerir → Predefinições** e configurar as definições avançadas do tipo
   **Skip segment** com algo distinguível (ex. desmarcar *Visível antes de concluído*).
2. Adicionar um novo skip segment em `IV-A` pela timeline.
3. Abrir o formulário de edição do novo segmento: a definição da predefinição **está aplicada**.
   - ❌ **Falha** se vier com o padrão de fábrica — a leitura dos defaults partiu.

### A.3 Pré-visualização de item do content bank

**Mexeu:** `getitem` passou a derivar o contexto do próprio registo e a honrar `is_view_allowed()`.

1. Como `prof`, em `IV-A` → **Interações**, adicionar uma interação do tipo **Content bank**.
2. No modal, a lista de itens do content bank de A aparece.
3. Clicar num item para **pré-visualizar**. O conteúdo H5P renderiza no painel de pré-visualização.
   - ❌ **Falha** se o painel ficar vazio ou a consola mostrar erro do web service. É o sintoma de
     `is_view_allowed()` a recusar, ou do contexto errado a chegar ao `$PAGE`.
4. Gravar a interação. Reproduzir como `aluno`: a interação abre e o H5P carrega.
   - Este passo é o que confirma que o caminho de reprodução — que é o fragmento, **não** o
     `getitem` — continua intacto.

### A.4 Tooltip do relatório (o caminho do `reportView`)

**Mexeu:** os segmentos do `reportView` passaram a ser escapados na interpolação, e o segmento de
classe reduzido a caracteres de nome de classe.

Este é o item mais importante da Parte A: é onde um escape a mais estraga a apresentação.

1. Como `aluno`, completar a interação de content bank de A.2/A.3 até obter pontuação.
2. Como `prof`, abrir `IV-A` → **Relatório**.
3. Na célula do aluno para essa interação, passar o rato por cima. O tooltip mostra **quatro coisas**:
   - data e hora da conclusão,
   - duração,
   - pontuação no formato `x/y`,
   - e a célula mostra o **ícone** (tique verde) mais o XP por baixo.
   - ❌ **Falha** se o tooltip não abrir, se mostrar `&amp;` / `&#39;` / `&quot;` literais, ou se o
     ícone desaparecer. Texto escapado a mais aparece como entidade visível; ícone em falta significa
     que o `safeReportClass` rejeitou uma classe legítima.
4. Repetir com uma interação de outro tipo (ex. **Rich text** com conclusão manual), que passa pelo
   renderizador base em `amd/src/type/base.js`, não pelo do content bank. O tooltip mostra data e
   duração.
5. **Repetir os passos 3 e 4 em m405.** O sufixo dos atributos Bootstrap muda (`data-toggle` vs
   `data-bs-toggle`) conforme a versão, e um tooltip que não abre em 4.05 é a assinatura clássica
   desse problema.

### A.5 Poster image

**Mexeu:** `PARAM_URL` nos dois formulários, normalização única no `view.php`, escape nos dois sinks.

**Risco real:** o `PARAM_URL` rejeitar um URL legítimo de provider e o poster desaparecer.

1. Criar uma atividade nova em A com fonte **URL** apontando a um vídeo do **YouTube** e outra a um do
   **Vimeo**. Deixar o poster ser detetado automaticamente.
2. Abrir cada uma como `aluno`. O ecrã inicial mostra a **imagem de fundo** do vídeo.
   - ❌ **Falha** se o fundo ficar liso/preto. É o sintoma de o `clean_param(PARAM_URL)` ter rejeitado
     a thumbnail do provider.
3. Inspecionar o elemento `#start-screen` no browser: o `style` tem `background: url(...)` com o URL
   completo, e `&` aparece como `&amp;` **no HTML fonte** mas o URL carrega. Isso é o correto.
4. Confirmar que existe `<img id="posterimagehidden">` com `src` preenchido.
   - Se estiver vazio, o poster foi rejeitado e o player perde o seu próprio poster.
5. Repetir com **poster personalizado**: nas definições rápidas da atividade, carregar uma imagem
   própria e confirmar que aparece.

### A.6 Upload de vídeo pelo formulário da atividade

**Mexeu:** `video_upload_form` deixou de ler `usercontextid` do payload.

1. Criar uma atividade nova em A, escolher fonte **Upload**, e carregar um ficheiro de vídeo.
2. O ficheiro é aceite, o nome preenche o campo **Nome** e o player pré-visualiza.
   - ❌ **Falha** se o upload não resolver para um URL — significa que a área de rascunho passou a ser
     procurada no contexto errado.

### A.7 Célula de reação no relatório de utilizador

**Só se `local_ivreaction` estiver instalado.** Se não estiver, saltar e anotar.

1. Como `aluno`, reagir a uma interação.
2. Como `prof`, abrir o perfil do aluno no curso → relatório de atividade → a linha de
   `mod_interactivevideo`.
3. A célula de reação mostra o emoji e o seu rótulo.
   - ❌ **Falha** se a célula ficar vazia — a chave da reação deixou de passar no `PARAM_ALPHANUMEXT`.

---

### A.8 Posição de retomada ao sair da página (sync 2.0.2)

**Mexeu:** o upstream 2.0.2 passou a gravar o ponto assistido de forma síncrona quando a aba é
escondida ou a página descarregada (`saveWatchedPoint` com `fetch keepalive`, `pagehide`), atrás de uma
trava de disparo único que impedia envio duplo — e nunca a limpava, pelo que só a **primeira** saída era
gravada. O fork removeu a trava: uma saída só é ignorada quando repete o ponto já gravado (é o que faz o
segundo evento de descarga) ou quando não há linha de conclusão (convidado). Nenhum gate automático
executa este JavaScript; o teste estrutural `tests/watchedpoint_leave_test.php` só garante que o código
continua lá.

**Risco real:** a posição de retomada congelar no primeiro momento em que o aluno olhou para outra aba.

1. Como `aluno`, numa atividade com vídeo de pelo menos 3 minutos e com **Pausar ao perder o foco**
   (`pauseonblur`) **desligado** nas opções de exibição, reproduzir até ~0:30.
2. Mudar para outra aba do browser **e ficar lá** ~60 s com o vídeo a tocar. **Fechar a aba sem voltar.**
3. Ler `lastviewed` da linha do aluno em `mdl_interactivevideo_completion` (ou reabrir a atividade e
   observar de onde retoma).
   - ✅ **Passa** se o valor está perto de 90 s.
   - ❌ **Falha** se ficou em ~30 s: é a trava de disparo único do upstream — a saída final não foi enviada.
     Este é o caso que a primeira versão do fix do fork (limpar a trava ao voltar) ainda perdia.
4. Repetir o padrão "esconder, voltar, ver mais, fechar": reproduzir até ~0:30, mudar de aba, esperar 5 s,
   voltar, reproduzir até ~2:00, fechar. `lastviewed` tem de ficar perto de 120 s.
5. Repetir os passos 1–4 com `pauseonblur` **ligado**: no passo 2 o vídeo pausa ao esconder, por isso o
   valor correto é o do momento em que a aba foi escondida (~30 s); no passo 4, ~120 s.
6. Convidado (se o acesso de convidado estiver ativo): reproduzir, esconder a aba e fechar. Nenhum
   pedido `update_watchedpoint` deve aparecer no separador Network — o cliente já não o envia sem
   `completionid`.

Não verificado no app Moodle: nessa superfície `pagehide`/`beforeunload` não disparam quando o
sistema mata a app suspensa, pelo que `visibilitychange` é o único caminho de gravação, e o suporte a
`fetch keepalive` no WKWebView não foi medido. Se o app importar, medir com `mdl app m502 up`.

## Parte B — o gate herdado, ainda por executar

Isto vem do PR #4 e nunca foi feito; o `CLAUDE.md` converteu-o em gate de pré-release. Não é
regressão deste PR, mas continua a bloquear release.

### B.1 Importação e cópia de interações

1. Numa interação de `IV-A` com **imagem embebida** no conteúdo, importar essa interação para outra
   atividade. A imagem **renderiza no destino**.
   - ❌ **Falha** se aparecer partida. É a exfiltração/perda de ficheiros entre contextos.
2. Colar uma interação **na mesma atividade**: o título ganha `(copy)` e o instante é deslocado.
3. Importar **renomeando e re-cronometrando**: ambos os valores são respeitados.
4. Importar um tipo de conteúdo que esteja **desativado** no modal de tipos de conteúdo.
   - ❌ **Falha** se a linha for inserida sem os ficheiros. O mapa de classes é a lista de
     *ativados*, não um inventário, e uma falha de lookup é silenciosa.

### B.2 Providers de vídeo, como aluno

Reproduzir uma atividade com cada um destes, autenticado como `aluno`:

- [ ] SoundCloud
- [ ] Rumble
- [ ] Rutube
- [ ] Spotify
- [ ] Panopto
- [ ] Bunny
- [ ] DynTube

O vídeo carrega e reproduz. Isto cobre o `get_from_url`, que está no caminho de reprodução do aluno.

### B.3 Metadados por arrastar-e-largar

Arrastar um link de vídeo de **cada** provider acima para uma página de curso. Título, poster e
duração resolvem.

Este é novo porque as consultas de provider corriam em `file_get_contents`, que não envia user agent,
e agora correm na `curl` do Moodle, que envia MoodleBot. Um provider que trate os dois de forma
diferente falha **em silêncio**, deixando o vídeo sem metadados.

### B.4 Feedback de aprovação/reprovação H5P

Como `aluno`, completar uma interação de content bank configurada com texto de aprovação e de
reprovação. O texto correto aparece nos dois casos.

---

## Registo

| # | Item | m502 | m405 | Notas |
|---|---|---|---|---|
| A.1 | Skip segment pela timeline | | | |
| A.2 | Defaults do curso | | | |
| A.3 | Pré-visualização content bank | | | |
| A.4 | Tooltip do relatório | | | |
| A.5 | Poster image | | | |
| A.6 | Upload de vídeo | | | |
| A.7 | Célula de reação | | | |
| A.8 | Posição de retomada ao sair | | | |
| B.1 | Importação e cópia | | | |
| B.2 | Providers de vídeo | | | |
| B.3 | Metadados por drag-and-drop | | | |
| B.4 | Feedback H5P | | | |

---

## Se algum item falhar

1. **Capturar antes de teorizar.** O erro exato da consola, ou o pedido de rede completo com o corpo
   da resposta. Lembrar que os erros AJAX deste plugin voltam com **HTTP 200** e a forma
   `error`/`errorcode` no corpo — o browser não os marca como falha.
2. **Anotar em que ponta falhou.** Um item que passa em m502 e falha em m405 é quase sempre
   vocabulário Bootstrap ou uma API que a ponta baixa não tem, não a lógica.
3. **Não corrigir sem um teste que reproduza.** Todos os defeitos desta série que voltaram, voltaram
   porque a correção não trouxe teste — e os gates estáticos não leem uma interpolação de dentro de um
   `.js` nem renderizam um template com valor hostil.
