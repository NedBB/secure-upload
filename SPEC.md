# Upload Plugin Spec (version 1.0)

Both the PHP and Node.js versions must follow these rules exactly.

## 1. Options and defaults

| Option            | Default            | Meaning                                     |
|-------------------|--------------------|---------------------------------------------|
| storageDir        | (required)         | Folder where files are saved                |
| allowedTypes      | ["jpg","png"]      | Only these extensions are accepted          |
| maxFileSize       | 5 MB               | Larger files are rejected                   |
| keepOriginalName  | false              | If false, files get a random name           |

If `storageDir` is missing or not writable, throw an error. Never guess a folder.

## 2. Always-blocked extensions

These are rejected even if the user adds them to `allowedTypes`:
php, phtml, phar, php5, jsp, asp, aspx, exe, sh, bat, htaccess

## 3. Filename rules

1. Ignore the user's filename for storage.
2. Stored name = 32 random hex characters + "." + validated extension
   Example: `a3f9c1e07b2d4856a1c3e9f0b7d24c68.jpg`
3. The original name may be saved as metadata only, after removing
   special characters.

## 4. Validation order

1. Check file size. If too big, reject with `FILE_TOO_LARGE`.
2. Get the extension (text after the LAST dot, lowercased).
   If blocked or not in `allowedTypes`, reject with `TYPE_NOT_ALLOWED`.
3. Read the first bytes of the file to detect the real type.
   If it can't be detected, reject with `MIME_MISMATCH`.
   If it doesn't match the extension, reject with `MIME_MISMATCH`.
4. Build the final path and confirm it is inside `storageDir`.
   If not, reject with `INVALID_PATH`.
5. Save to a temporary name, then rename to the final name.

## 5. Error codes

| Code              | When it happens                          |
|-------------------|------------------------------------------|
| FILE_TOO_LARGE    | File is over `maxFileSize`               |
| TYPE_NOT_ALLOWED  | Extension is blocked or not allowed      |
| MIME_MISMATCH     | Real content doesn't match the extension |
| INVALID_PATH      | Final path is outside `storageDir`       |
| CONFIG_ERROR      | Bad or missing configuration             |
| UPLOAD_FAILED     | Upload transfer or file write failed     |

Errors must never include file paths or system details.

## 6. File permissions

- Folders: 0750
- Files: 0640
- Never executable.