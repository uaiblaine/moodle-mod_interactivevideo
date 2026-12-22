# VS64_broken_callback_keeps_its_source: what the broken callback added before it threw is kept.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$sources = array_merge($sources, $hook->get_sources());
            } catch (\Throwable $e) {~;
    $to = q~$sources = array_merge($sources, $hook->get_sources());
            } catch (\Throwable $e) {
                $sources = array_merge($sources, $hook->get_sources());~;
}
s/\Q$from\E/$to/;
