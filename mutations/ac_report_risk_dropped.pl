# AC_REPORT_RISK_DROPPED: the report capability does not say it shows personal data.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~RISK_XSS | RISK_PERSONAL~;
    $to = q~RISK_XSS~;
}
s/\Q$from\E/$to/;
