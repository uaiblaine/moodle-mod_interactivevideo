# UG_watermark_is_the_end: The watermark is the resumed run's time, not the period's start.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$store->set(reconciler_state::LAST_RUN, (string) $start);~;
    $to = q~$store->set(reconciler_state::LAST_RUN, (string) $now);~;
}
s/\Q$from\E/$to/;
