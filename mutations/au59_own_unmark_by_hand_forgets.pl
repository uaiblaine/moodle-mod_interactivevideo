# AU59_OWN_UNMARK_BY_HAND_FORGETS: a completion marked by hand and taken back through the type's service forgets the XP a teacher gave.
BEGIN {
    $from = q~&& ($ownunmark || in_array($completioninputs['tracking'][$toggledid], ['manual', 'view'], true))~;
    $to = q~&& $ownunmark~;
}
s/\Q$from\E/$to/;
