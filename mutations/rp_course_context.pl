# RP_COURSE_CONTEXT: the full-name capability is read in the page's context, the course's on the client-side report.
BEGIN {
    $from = q~        $this->canviewfullnames = has_capability('moodle/site:viewfullnames', $context);~;
    $to = q~        $this->canviewfullnames = has_capability('moodle/site:viewfullnames', $page->context);~;
}
s/\Q$from\E/$to/;
