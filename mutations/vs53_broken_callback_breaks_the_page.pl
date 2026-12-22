# VS53_broken_callback_breaks_the_page: no catch: a callback that throws breaks whoever asks for the sources.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~} catch (\Throwable $e) {
            $sources = [];~;
    $to = q~} catch (\LogicException $e) {
            $sources = [];~;
}
s/\Q$from\E/$to/;
