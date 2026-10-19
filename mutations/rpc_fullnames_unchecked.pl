# RPC_fullnames_unchecked: Every viewer gets the alternative full name beside the picture.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$this->canviewfullnames = has_capability('moodle/site:viewfullnames', $page->context);~;
    $to = q~$this->canviewfullnames = true;~;
}
s/\Q$from\E/$to/;
