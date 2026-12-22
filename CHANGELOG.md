# Changelog

## 1.6.1

Only for those who use `nameModel()`. Without it, detection does not change.

Fixed:

- With the name model on, a rare surname could go out in the clear although the lists had it, because the model had the last word. In Spanish and Catalan, a word that is nothing but a name and comes with another name or with an honorific ("Ana Zubizarreta", "Sr. Zubizarreta") is now hidden whatever the model says. In a test of 450 legal sentences with rare names, the name words left in the clear go from 6.7% to 0.7% (3.8% with the lists alone). In exchange, a few more names of places and brands are hidden ("Arabia Saudita"), still far fewer than with the lists alone.

## 1.6.0

**Security: update if you pass a single message to a session.** From 1.1.0, when sessions came, to 1.5.0, `$session->anonymize($message, 'content')` returned the message as it was, with its personal data in the clear and no error, because it looked for the key only inside each element of a list. A list of messages was always anonymized.

Fixed:

- A session takes one array with keys (`$anon->anonymize($message, 'content')`) as well as a list of them. The keys are looked for in the array and in the arrays inside it. The same goes for `anonymizeJson()`, `restore()` and `restoreJson()`.
- An object where the text should be (a list of models, a DTO on the way to the key) throws an `InvalidArgumentException`. It was skipped without a word, and its data went out in the clear.
- `anonymize()` notices when a text is a JSON object or array and reads its values decoded. A DNI after a line break (`"Datos:\n12345678Z"`) or an escaped name (`"Garc\u00eda"`) went out in the clear unless you called `anonymizeJson()`.
- `restore()` notices it too, and escapes each value as it goes back. A phone split by a line break left a JSON that `json_decode()` rejected unless you called `restoreJson()`.

Changed:

- A number that holds personal data, inside a text that is JSON, comes back from `anonymize()` as a string: `{"phone":612345678}` is `{"phone":"«TEL_1»"}`. It was `{"phone":«TEL_1»}`, which is not valid JSON. It stays a string once restored.
- German and Portuguese detect names with lists of their own, so some texts in those languages get other tokens than before.

Added:

- `nameModel()`, an optional model that tells names from ordinary words, and `php artisan laranon:install-model` to download it. Without it, detection does not change.

`stream()` restores text, not JSON: it gets chunks and cannot know what the whole is. Put the chunks together and call `restore()`.

`anonymizeJson()` and `restoreJson()` are still there, for JSON with text around it or cut before its end.
