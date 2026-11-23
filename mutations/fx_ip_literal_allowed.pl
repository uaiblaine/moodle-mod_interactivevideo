# FX_ip_literal_allowed: an IP literal passes the shape check.
BEGIN {
    $from = q~\core\ip_utils::is_domain_name($host);~;
    $to = q~$host !== '';~;
}
s/\Q$from\E/$to/;
