# AU87_CHAPTER_STAYS_IN_THE_HISTORY: A chapter keeps a place in the browser's history.
BEGIN {
    $from = q~window.history.replaceState({aid: to}, '', url);~;
    $to = q~~;
}
s/\Q$from\E/$to/;
