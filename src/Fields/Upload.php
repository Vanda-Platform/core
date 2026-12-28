<?php

declare(strict_types=1);

namespace Vanda\Fields;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Vanda\Attachments\Attachment;
use Vanda\Attachments\LinkTaken;
use Vanda\Layouts\Avatar;
use Symfony\Component\Mime\MimeTypes;
use Throwable;
use Vanda\Schema\SchemaContext;
use Vanda\VandaException;

/**
 * File upload into Orchid's `attachments` table. The value is an attachment id,
 * or a list of ids with ->multiple():
 *
 *     Upload::make('form.cover')->label('Cover')->image()->maxSize(5),
 *     Upload::make('form.files')->multiple()->accept('.pdf,.xlsx')->maxFiles(10)->group('documents'),
 *
 *     // in the action
 *     $page->syncAttachments($this->form->files, 'documents');
 *
 * Files are sent to the screen's own URL, so its #[Can] and middleware apply,
 * and are checked against this field's rules on the server.
 *
 * A picture kept as a URL in the model's own column, cropped in the browser first
 * (Orchid's Cropper with targetRelativeUrl()):
 *
 *     Upload::make('form.photo')->image()
 *         ->target(UploadTarget::RelativeUrl)          // "/storage/2026/01/15/abc.jpg"
 *         ->crop(Crop::size(556, 322)->label('Preview'), Crop::ratio(1, 1)->label('Square'))
 *         ->customCrop(),                               // the user may pick other proportions
 */
final class Upload extends Field
{
    private bool $multiple = false;

    private ?string $accept = null;

    /** Megabytes. */
    private float $maxSize = 10;

    private ?int $maxFiles = null;

    private ?string $disk = null;

    private ?string $group = null;

    private ?string $avatar = null;

    private UploadTarget $target = UploadTarget::Id;

    /** @var list<Crop> */
    private array $crops = [];

    private bool $customCrop = false;

    private ?string $directory = null;

    private bool $details = false;

    /** The folder of editable links with a trailing slash ("" is the root of the disk), null without editableLink(). */
    private ?string $linkDirectory = null;

    /** @var null|Closure(Attachment, Attachment): (bool|string) */
    private ?Closure $mayReplace = null;

    /** WebP quality (1–100) set with ->webp(), false after ->keepFormat(), null: the default (see webpQuality()). */
    private int|false|null $webp = null;

    /** The quality images are re-encoded at by default: hardly visible, and several times lighter than a camera's JPEG. */
    public const WEBP_QUALITY = 85;

    public function type(): string
    {
        return 'upload';
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    /**
     * Allowed types as in the HTML accept attribute: "image/*", ".pdf,.xlsx", "application/pdf".
     *
     * HTML, SVG, XML and JavaScript files are refused unless named here by extension or exact type
     * (".svg", "image/svg+xml"): served from the panel's own domain, they run scripts as its users.
     * Accept them only on a disk served from another domain.
     */
    public function accept(string $accept): static
    {
        $this->accept = $accept;

        return $this;
    }

    public function image(): static
    {
        return $this->accept('image/*');
    }

    public function maxSize(float $megabytes): static
    {
        $this->maxSize = $megabytes;

        return $this;
    }

    public function maxFiles(int $count): static
    {
        $this->maxFiles = $count;

        return $this;
    }

    /**
     * Filesystem disk; config('vanda.attachments.disk') by default.
     */
    public function disk(string $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    /**
     * A round photo with "Upload photo" and "Remove" buttons, for a person's picture.
     * Until a photo is uploaded, the initials of this name are shown.
     */
    public function avatar(string $name): static
    {
        $this->avatar = $name;
        $this->multiple = false;

        return $this->image();
    }

    /**
     * Stored in the attachment's `group` column, to keep several upload fields of one model apart.
     */
    public function group(string $group): static
    {
        $this->group = $group;

        return $this;
    }

    /**
     * What the field keeps: the attachment id (default) or the file's URL, for a model
     * that stores the picture's address in its own column.
     */
    public function target(UploadTarget $target): static
    {
        $this->target = $target;

        return $this;
    }

    /**
     * Images are cropped in the browser before they are uploaded; the user picks one of these.
     * An image already in the field can be cropped again.
     */
    public function crop(Crop ...$crops): static
    {
        $this->crops = array_values($crops);

        return $this;
    }

    /**
     * Besides the crops from the code, the user may crop freely, type their own proportions
     * or size (remembered in their browser), or upload the image as it is.
     */
    public function customCrop(bool $allowed = true): static
    {
        $this->customCrop = $allowed;

        return $this;
    }

    /**
     * JPEG, PNG and BMP pictures are re-encoded as WebP in the browser before they are sent: a photo
     * from a phone weighs several times less, and the eye hardly sees a difference at quality 85.
     * A picture that would not get lighter, GIFs (animation) and SVGs stay as they are, and so does
     * everything in a browser that cannot write WebP. The cropper writes its result as WebP too.
     *
     * On by default for picture fields (->image(), ->avatar(), ->crop()); a field that also takes
     * documents keeps its files unless this is called:
     *
     *     Upload::make('form.photo')->image()                     // WebP at 85
     *     Upload::make('form.photo')->image()->webp(quality: 92)  // finer
     *     Upload::make('form.logo')->image()->keepFormat()        // PNG stays PNG
     */
    public function webp(int $quality = self::WEBP_QUALITY): static
    {
        if ($quality < 1 || $quality > 100) {
            throw new VandaException("Upload [{$this->path()}]->webp({$quality}): the quality is a number from 1 to 100, e.g. ->webp(85).");
        }
        $this->webp = $quality;

        return $this;
    }

    /**
     * Pictures are sent as they are, never re-encoded as WebP (see webp()).
     */
    public function keepFormat(): static
    {
        $this->webp = false;

        return $this;
    }

    /**
     * The WebP quality the browser re-encodes pictures at, or null when they keep their format:
     * the one set with webp(), else 85 for a field that takes only pictures (and WebP among them).
     */
    public function webpQuality(): ?int
    {
        if ($this->webp === false) {
            return null;
        }

        $types = array_filter(array_map('trim', explode(',', strtolower((string) $this->accept))));
        $takesWebp = $types === [] || array_intersect($types, ['image/*', 'image/webp', '.webp']) !== [];

        if (is_int($this->webp)) {
            if (! $takesWebp) {
                throw new VandaException("Upload [{$this->path()}] converts pictures to WebP (->webp()), but ->accept('{$this->accept}') refuses WebP files. Add \"image/webp\" to accept(), or remove ->webp().");
            }

            return $this->webp;
        }

        $pictures = $types !== [] && array_filter($types, static fn (string $type) => ! str_starts_with($type, 'image/')
            && ! in_array($type, ['.jpg', '.jpeg', '.png', '.webp', '.gif', '.bmp', '.avif'], true)) === [];

        return ($pictures || $this->avatar !== null || $this->crops !== []) && $takesWebp ? self::WEBP_QUALITY : null;
    }

    /**
     * Folder on the disk instead of the dated one ("2026/01/15/"), e.g. 'posts'.
     */
    public function directory(string $directory): static
    {
        $this->directory = $directory;

        return $this;
    }

    /**
     * Every file gets a "File details" window: the name shown to people, the alternative text of a
     * picture, a description and the link to the file (Orchid's "File Information"):
     *
     *     Upload::make('form.files')->multiple()->group('files')->details()
     *
     * They are columns of the attachment (`original_name`, `alt`, `description`): the file on the disk
     * and its address stay as they are. The window saves at once, not with the page's button, and like
     * the upload itself it is open to whoever may edit this field: make the field ->readonly() for those
     * who may only look. A URL with no attachment behind it has nothing to edit.
     */
    public function details(bool $details = true): static
    {
        $this->details = $details;

        return $this;
    }

    public function hasDetails(): bool
    {
        return $this->details;
    }

    /**
     * Files get a readable link instead of a random one, and the "File details" window (see details())
     * lets the user change it. A new file takes the link from its own name, "IFU Optishine.pdf" →
     * /storage/IFU-Optishine.pdf, and a number at the end when that link is taken:
     *
     *     Upload::make('form.files')->multiple()->editableLink()             // /storage/price.pdf
     *     Upload::make('form.files')->multiple()->editableLink('documents')  // /storage/documents/price.pdf
     *
     * The file itself moves on the disk, at once: the old link stops working. A link that opens another
     * file is refused, unless $replace allows to take it over: true asks the user first, a string is the
     * reason shown instead. The other file then gets a random link and stays wherever it is attached:
     *
     *     ->editableLink(replace: fn (Attachment $holder, Attachment $file) => $holder->group === 'docs' ?: 'Used by a page')
     *
     * Such a link keeps its address while the file behind it changes, so the web server must not let
     * browsers keep it for days: send "Cache-Control: no-cache" for this folder.
     *
     * @param null|Closure(Attachment, Attachment): (bool|string) $replace
     */
    public function editableLink(string $directory = '', ?Closure $replace = null): static
    {
        $directory = trim($directory, '/');
        $this->linkDirectory = $directory === '' ? '' : $directory.'/';
        $this->mayReplace = $replace;

        return $this->details();
    }

    /** Never stored: a web server could run them, or they rewrite its rules (any "php" with digits too). */
    private const FORBIDDEN = ['php', 'phtml', 'phtm', 'phar', 'pht', 'phps', 'cgi', 'pl', 'py', 'rb', 'sh', 'asp', 'aspx', 'jsp', 'jspx', 'htaccess', 'htpasswd'];

    /**
     * Served as a page or a script (web servers pick the type by extension): stored only when
     * ->accept() names them. A file without an extension gets one from its content first.
     */
    private const ACTIVE = ['html', 'htm', 'xhtml', 'xht', 'shtml', 'shtm', 'svg', 'svgz', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'swf', 'hta', 'mht', 'mhtml'];

    /**
     * Checks the file against this field and stores it. The file is kept under its own extension
     * only when that extension is safe: a name the web server would run, or one a browser would
     * open as a page on the panel's domain, is refused (see ->accept()).
     *
     * @throws ValidationException
     */
    public function store(UploadedFile $file): Attachment
    {
        Validator::make(['file' => $file], ['file' => ['required', 'file', 'max:'.(int) round($this->maxSize * 1024)]])->validate();

        // "x.pHp " and "x.php." end up as .php on some systems: compare what a disk would keep.
        $extension = strtolower(pathinfo(rtrim($file->getClientOriginalName(), " .\t\n\r\0\x0B"), PATHINFO_EXTENSION));
        $extension = $extension === '' ? strtolower((string) $file->guessExtension()) : $extension;
        $mime = strtolower((string) $file->getMimeType());
        $types = array_filter(array_map('trim', explode(',', strtolower((string) $this->accept))));

        $forbidden = preg_match('/^[a-z0-9]{0,16}$/', $extension) !== 1
            || in_array($extension, self::FORBIDDEN, true)
            || preg_match('/^php\d+$/', $extension) === 1
            || str_starts_with(strtolower($file->getClientOriginalName()), '.ht');
        $active = in_array($extension, self::ACTIVE, true);
        $named = in_array('.'.$extension, $types, true) || in_array($mime, $types, true);

        if ($forbidden || ($active && ! $named)) {
            throw ValidationException::withMessages(['file' => [__('vanda::upload.forbidden')]]);
        }

        // Several accepted types mean "any of them".
        if ($types !== [] && array_filter($types, fn (string $type) => $this->matchesType($extension, $mime, $type)) === []) {
            throw ValidationException::withMessages(['file' => [__('vanda::upload.type', ['types' => $this->accept])]]);
        }

        return Attachment::store($file, $this->disk ?? (string) config('vanda.attachments.disk', 'public'), $this->group, Auth::id() === null ? null : (int) Auth::id(), $this->directory, $extension);
    }

    /**
     * Gives a file just uploaded the link made from its name (see editableLink()). Returns the question
     * for the user when that link opens a file that may be replaced: until they answer, the new file
     * has the next free one.
     */
    public function linkNew(Attachment $attachment): ?LinkTaken
    {
        if ($this->linkDirectory === null) {
            return null;
        }

        $name = pathinfo($attachment->original_name, PATHINFO_FILENAME);
        $link = trim(Str::limit(trim((string) preg_replace('/[^A-Za-z0-9_]+/', '-', Str::ascii($name, app()->getLocale())), '-_'), 100, ''), '-_');
        if ($link === '') {
            return null;
        }

        return $this->lockLinks(function () use ($attachment, $link): ?LinkTaken {
            $taken = null;
            try {
                $this->holders($attachment, $link);
            } catch (LinkTaken $exception) {
                $taken = $exception;
            } catch (ValidationException) {
                // Someone else's link: only the next free one is left.
            }

            $free = $link;
            for ($number = 2; $this->isTaken($attachment, $free); $number++) {
                $free = $link.'-'.$number;
            }
            $attachment->moveTo((string) $this->linkDirectory, $free);

            return $taken;
        });
    }

    /**
     * The attachment behind one of the field's values, or null when the field does not hold this value.
     *
     * @param mixed $current what the field holds now
     */
    public function attachmentIn(mixed $current, mixed $value): ?Attachment
    {
        $wanted = $this->normalize([$value]);

        return $wanted !== [] && in_array($wanted[0], $this->normalize((array) $current), true)
            ? ($this->attachmentsFor($wanted)[0] ?? null)
            : null;
    }

    /**
     * Saves what the "File details" window sent (see details()). `replace` is the id of the file
     * the user agreed to take the link from (see editableLink()).
     *
     * @param array<string, mixed> $details
     * @return list<Attachment> files that had to give their link up
     *
     * @throws ValidationException
     * @throws LinkTaken
     */
    public function saveDetails(Attachment $attachment, array $details): array
    {
        if ($this->linkDirectory !== null && is_string($details['link'] ?? null)) {
            $details['link'] = $this->linkName($details['link'], $attachment);
        }

        $data = Validator::make($details, [
            'name' => ['required', 'string', 'max:255'],
            'alt' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            // A file that still has a random link may keep it: the window sends nothing then.
            'link' => [...($this->linkOf($attachment) === null ? ['nullable'] : ['sometimes', 'required']), 'string', 'max:150', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/'],
            'replace' => ['nullable', 'integer'],
        ], [
            'link.regex' => __('vanda::upload.link_format'),
        ], [
            'name' => __('vanda::upload.name'),
            'alt' => __('vanda::upload.alt'),
            'description' => __('vanda::upload.description'),
            'link' => __('vanda::upload.link'),
        ])->validate();

        $blank = static fn (string $key): ?string => trim((string) ($data[$key] ?? '')) === '' ? null : trim((string) $data[$key]);

        $columns = [
            'original_name' => trim($data['name']),
            // Only pictures have an alternative text; the window does not ask for it elsewhere.
            ...($attachment->isImage() ? ['alt' => $blank('alt')] : []),
            'description' => $blank('description'),
        ];

        $link = $this->linkDirectory === null ? null : $blank('link');
        if ($link === null || $link === $this->linkOf($attachment)) {
            $attachment->update($columns);

            return [];
        }

        return $this->lockLinks(function () use ($attachment, $columns, $link, $data): array {
            $holders = $this->holders($attachment, $link, isset($data['replace']) ? (int) $data['replace'] : null);

            $disk = Storage::disk($attachment->disk);
            $old = ($holders[0] ?? null)?->relativePath();
            try {
                $attachment->getConnection()->transaction(function () use ($attachment, $columns, $link, $holders): void {
                    if ($holders !== []) {
                        $holders[0]->moveTo(date('Y/m/d').'/', Str::random(40), array_slice($holders, 1));
                    }
                    $attachment->moveTo((string) $this->linkDirectory, $link);
                    $attachment->update($columns);
                });
            } catch (Throwable $exception) {
                // The records are back where they were: the replaced file goes back to its link too.
                if ($old !== null && ! $disk->exists($old) && $disk->exists($holders[0]->relativePath())) {
                    $disk->move($holders[0]->relativePath(), $old);
                }

                throw $exception;
            }

            return $holders;
        });
    }

    /**
     * The editable part of the file's link, or null while the link is a random one.
     */
    private function linkOf(Attachment $attachment): ?string
    {
        return $this->linkDirectory !== null && $attachment->path === $this->linkDirectory ? $attachment->name : null;
    }

    /**
     * What the user typed or pasted, down to the name: "https://site.ru/storage/price.pdf" → "price".
     */
    private function linkName(string $link, Attachment $attachment): string
    {
        $link = trim($link);
        $link = str_contains($link, '/') ? (string) Str::afterLast(rtrim($link, '/'), '/') : $link;
        $suffix = '.'.strtolower((string) $attachment->extension);

        return $suffix !== '.' && str_ends_with(strtolower($link), $suffix) ? substr($link, 0, -strlen($suffix)) : $link;
    }

    /**
     * Records of the file this link opens now, all of which may give it up; none when it is free.
     *
     * @return list<Attachment>
     *
     * @throws ValidationException when the link has to stay with its file
     * @throws LinkTaken when the user has not agreed to replace that file ($agreed is its id)
     */
    private function holders(Attachment $attachment, string $link, ?int $agreed = null): array
    {
        $holders = $this->recordsAt($attachment, $link);
        if ($holders === []) {
            // A file on the disk that no record knows about is not ours to overwrite.
            return $this->isTaken($attachment, $link) ? throw $this->refused(__('vanda::upload.link_taken')) : [];
        }

        foreach ($holders as $holder) {
            $answer = $this->mayReplace === null ? false : ($this->mayReplace)($holder, $attachment);
            if ($answer !== true) {
                throw $this->refused(is_string($answer) ? $answer : __('vanda::upload.link_taken'));
            }
        }

        return $holders[0]->id === $agreed ? $holders : throw new LinkTaken($link, $holders[0]);
    }

    private function refused(string $message): ValidationException
    {
        return ValidationException::withMessages(['link' => [$message]]);
    }

    /**
     * Other records at this link. Letter case makes no difference: "IFU.pdf" and "ifu.pdf" are
     * one file on some disks, and one link to people.
     *
     * @return list<Attachment>
     */
    private function recordsAt(Attachment $attachment, string $link): array
    {
        return Attachment::query()
            ->where(['disk' => $attachment->disk, 'path' => $this->linkDirectory, 'extension' => $attachment->extension])
            ->whereRaw('lower(name) = ?', [strtolower($link)])
            ->whereKeyNot($attachment->id)
            ->orderBy('id')->get()->all();
    }

    private function isTaken(Attachment $attachment, string $link): bool
    {
        // The file's own link in another letter case is not somebody else's.
        if (strcasecmp((string) $this->linkOf($attachment), $link) === 0) {
            return false;
        }

        return $this->recordsAt($attachment, $link) !== []
            || Storage::disk($attachment->disk)->exists($this->linkDirectory.$link.($attachment->extension ? '.'.$attachment->extension : ''));
    }

    /**
     * One change of links at a time: two files uploaded together must not get the same one.
     *
     * @template T
     *
     * @param Closure(): T $change
     * @return T
     */
    private function lockLinks(Closure $change): mixed
    {
        return Cache::lock('vanda.attachments.links', 30)->block(10, $change);
    }

    /**
     * What the browser shows for one attachment of this field.
     *
     * @return array<string, mixed>
     */
    public function describeFile(Attachment $attachment): array
    {
        return [
            ...$attachment->toUpload(),
            ...($this->details ? ['alt' => $attachment->alt, 'description' => $attachment->description] : []),
            ...($this->linkDirectory !== null ? ['link' => $this->linkOf($attachment)] : []),
            'value' => $this->valueOf($attachment),
        ];
    }

    /**
     * What this field keeps for the attachment: its id or its URL (see target()).
     */
    public function valueOf(Attachment $attachment): int|string|null
    {
        return match ($this->target) {
            UploadTarget::Id => $attachment->id,
            UploadTarget::Url => $attachment->storageUrl(),
            UploadTarget::RelativeUrl => ($url = $attachment->storageUrl()) === null ? null : (string) parse_url($url, PHP_URL_PATH),
        };
    }

    /**
     * What the browser shows for these values: name, size, type and link of every file.
     * A URL with no attachment behind it (stored before Vanda) is shown by its file name.
     *
     * @param list<mixed> $values
     * @return list<array<string, mixed>>
     */
    public function describe(array $values): array
    {
        $values = $this->normalize($values);
        $found = [];
        foreach ($this->attachmentsFor($values) as $attachment) {
            $found[(string) $this->valueOf($attachment)] = $attachment;
        }

        return array_values(array_map(function (int|string $value) use ($found): array {
            $attachment = $found[(string) $value] ?? null;
            if ($attachment !== null) {
                return $this->describeFile($attachment);
            }

            $name = basename((string) parse_url((string) $value, PHP_URL_PATH));
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

            return [
                'name' => $name,
                'mime' => MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'application/octet-stream',
                'extension' => $extension === '' ? null : $extension,
                'url' => is_string($value) ? $value : null,
                'value' => $value,
            ];
        }, array_filter($values, static fn ($value) => is_string($value) || isset($found[(string) $value]))));
    }

    /**
     * Keeps ids that were already in the field and files this user has just uploaded,
     * so nobody can attach someone else's file by typing its id.
     *
     * @return int|list<int>|null
     */
    public function sanitize(mixed $value, mixed $current = null): int|string|array|null
    {
        $values = $this->normalize((array) $value);
        $known = $this->normalize((array) $current);
        $fresh = array_values(array_diff($values, $known));

        if ($fresh !== []) {
            $own = array_map(fn (Attachment $attachment) => $this->valueOf($attachment), array_filter(
                $this->attachmentsFor($fresh),
                static fn (Attachment $attachment) => $attachment->user_id === (Auth::id() === null ? null : (int) Auth::id()),
            ));
            $values = array_values(array_filter($values, static fn (int|string $item) => in_array($item, $known, true) || in_array($item, $own, true)));
        }

        if ($this->maxFiles !== null) {
            $values = array_slice($values, 0, $this->maxFiles);
        }

        return $this->multiple ? $values : ($values[0] ?? null);
    }

    protected function fieldProperties(SchemaContext $context): array
    {
        if ($this->details && $this->avatar !== null) {
            throw new VandaException("Upload [{$this->path()}] is an ->avatar(), which has no list of files to open ->details() from. Remove ->details(), or use ->image() instead of ->avatar().");
        }

        if ($this->linkDirectory !== null && $this->target !== UploadTarget::Id) {
            throw new VandaException("Upload [{$this->path()}] keeps the file's URL (->target()), which ->editableLink() would break when the link changes. Keep the attachment id instead: remove ->target().");
        }

        return [
            'multiple' => $this->multiple,
            'accept' => $this->accept,
            'maxSize' => $this->maxSize * 1024 * 1024,
            'maxFiles' => $this->maxFiles,
            'avatar' => $this->avatar === null ? null : ['initials' => Avatar::initials($this->avatar), 'hue' => Avatar::hue($this->avatar)],
            'files' => $this->describe((array) data_get($context->state, $this->path())),
            'crop' => $this->crops === [] ? null : array_map(static fn (Crop $crop) => $crop->toSchema(), $this->crops),
            'customCrop' => $this->customCrop,
            'webp' => $this->webpQuality(),
            'details' => $this->details,
            'linkBase' => $this->linkDirectory === null ? null : (new Attachment(['disk' => $this->disk ?? (string) config('vanda.attachments.disk', 'public'), 'path' => $this->linkDirectory, 'name' => '']))->url(),
        ];
    }

    /**
     * Ids as integers, URLs as non-empty strings, each once.
     *
     * @param array<mixed> $values
     * @return list<int|string>
     */
    private function normalize(array $values): array
    {
        $values = $this->target === UploadTarget::Id
            ? array_map('intval', array_filter($values, 'is_numeric'))
            : array_filter($values, static fn ($value) => is_string($value) && $value !== '');

        return array_values(array_unique($values));
    }

    /**
     * Attachments behind these values. A URL is matched by the stored file name, then compared whole.
     *
     * @param list<int|string> $values
     * @return list<Attachment>
     */
    private function attachmentsFor(array $values): array
    {
        if ($values === []) {
            return [];
        }

        if ($this->target === UploadTarget::Id) {
            return Attachment::query()->whereKey($values)->get()->all();
        }

        $names = array_map(static fn ($url) => pathinfo((string) parse_url((string) $url, PHP_URL_PATH), PATHINFO_FILENAME), $values);

        return array_values(array_filter(
            Attachment::query()->whereIn('name', array_unique($names))->get()->all(),
            fn (Attachment $attachment) => in_array($this->valueOf($attachment), $values, true),
        ));
    }

    /**
     * "image/*" does not let SVG in: an SVG opened from the same site can run scripts.
     * Accept it explicitly with ".svg" or "image/svg+xml". A wildcard type also needs the file's
     * extension to be one of the type's own ("photo.jpg" with JPEG inside), so an image is never
     * stored under a name a browser reads as something else.
     */
    private function matchesType(string $extension, string $mime, string $type): bool
    {
        return match (true) {
            str_starts_with($type, '.') => $extension === substr($type, 1),
            str_ends_with($type, '/*') => str_starts_with($mime, substr($type, 0, -1))
                && $mime !== 'image/svg+xml'
                && in_array($extension, MimeTypes::getDefault()->getExtensions($mime), true),
            default => $mime === $type,
        };
    }
}
