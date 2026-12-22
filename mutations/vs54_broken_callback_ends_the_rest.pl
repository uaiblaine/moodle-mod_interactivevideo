# VS54_broken_callback_ends_the_rest: the sources of the callbacks after the broken one are lost, as with one catch around the dispatch.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~} catch (\Throwable $e) {
            $sources = [];~;
    $to = q~} catch (\Throwable $e) {
            return $hook->get_sources();~;
}
s/\Q$from\E/$to/;
