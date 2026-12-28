<?php

namespace App\Support\Security;

/**
 * Validation patterns for short plain-text values that end up inside web
 * pages, PDFs, emails and SMS (company names, people's names, greetings).
 *
 * Escaping on output stays the main defence; these rules stop markup, links
 * and line breaks from being stored at all, so a name can never carry a
 * script, a phishing link or a forged second line into an email.
 */
class SafeText
{
    /** Company / site name: no < > " ` or control characters. */
    public const NAME = 'not_regex:/[<>"`\\x00-\\x1f\\x7f]/u';

    /** A person's name (any script): no markup, line breaks, links, ':' or '@'. */
    public const PERSON = 'not_regex:/([<>"`\\x00-\\x1f\\x7f@:\\\\]|www\\.)/iu';

    /** Free one-line text: no markup characters, no line breaks, no web links. */
    public const LINE = 'not_regex:/([<>`\\x00-\\x1f\\x7f]|https?:|www\\.)/iu';
}
