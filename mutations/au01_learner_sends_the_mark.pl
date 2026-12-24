# AU01_LEARNER_SENDS_THE_MARK: the browser can send the mark of an override.
BEGIN {
    $from = q~        unset($detail->xpOverridden, $detail->overriddenXp, $detail->overriddenPercent);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
