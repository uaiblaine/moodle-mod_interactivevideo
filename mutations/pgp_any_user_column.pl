# PGP_any_user_column: A user column the report does not show filters the report.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if ($index === false || !in_array($name, $this->rows->get_report_fields(), true)) {~;
    $to0 = q~if ($index === false) {~;
}
s/\Q$from0\E/$to0/;
