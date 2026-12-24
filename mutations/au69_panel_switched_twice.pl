# AU69_PANEL_SWITCHED_TWICE: every new side panel binds its switcher again.
BEGIN {
    $from = q~$(document).off('click.ivsidebar').on('click.ivsidebar',~;
    $to = q~$(document).on('click',~;
}
s/\Q$from\E/$to/;
