# CCR_rule_unrounded: The percentage rule compares the unrounded quotient again.
BEGIN {
    $from = q~$usercompletion = \interactivevideo_util::calculate_completion_percentage(~;
    $to = q~$usercompletion = (fn($done, $all) => count(array_intersect($done, $all)) / max(1, count($all)) * 100)((array) $usercompletion, $relevantitems);
            $unused = max(~;
}
s/\Q$from\E/$to/;
