# S409_form_ignores_the_source.
BEGIN {
    $from = q~$sourcepanel = \mod_interactivevideo\local\videosource\upload::panel(~;
    $to = q~$sourcepanel = null && \mod_interactivevideo\local\videosource\upload::panel(~;
}
s/\Q$from\E/$to/;
