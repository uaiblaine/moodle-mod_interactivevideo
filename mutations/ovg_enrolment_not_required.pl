# OVG_enrolment_not_required: a completion row counts whether or not its user is enrolled.
BEGIN {
    $from = q~AND c.userid IN ($enrolledsql)~;
    $to = q~AND (c.userid IN ($enrolledsql) OR c.userid > 0)~;
}
s/\Q$from\E/$to/;
