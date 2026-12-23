# LR11_only_the_crossing_beat: only the beat that reaches the rule has completion evaluated.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~            $kept = ranges::from_json($row->ranges, $length);~;
    $to0 = q~            $before = self::percent(ranges::from_json($summary->ranges, (float) $summary->length), $start, $end);
            $kept = ranges::from_json($row->ranges, $length);~;
    $from1 = q~        self::update_completion($cm, $userid, $after);~;
    $to1 = q~        if ($before < (int) ($cm->customdata['customcompletionrules']['watchedpercent'] ?? 0)) {
            self::update_completion($cm, $userid, $after);
        }~;
}
s/\Q$from0\E/$to0/;
s/\Q$from1\E/$to1/;
