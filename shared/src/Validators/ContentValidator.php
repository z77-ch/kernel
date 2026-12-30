<?php

namespace Z77\Shared\Validators;

use Z77\Persistence\Validation\EntityValidator;
use Z77\Shared\Content\BlockSchemaValidator;
use Z77\Shared\Content\Blueprint;
use Z77\Shared\Content\DocumentReferences;
use Z77\Shared\Entities\Content;
use Z77\Shared\Repositories\ContentRepository;

class ContentValidator extends EntityValidator
{
    /**
     * @param list<string> $knownTypes registered block type names (from BlockRegistry::types())
     * @param string $rawBlocksJson the raw blocks string from the editor textarea
     *        (used to report JSON parse errors — the entity has already swallowed
     *        invalid JSON into an empty array)
     * @param array<string, list<array<string, mixed>>> $schemas type ⇒ field descriptors;
     *        when given, every known-type block's values are checked against its schema
     *        (ADR-044: required, maxLength, list min/max, URL scheme)
     */
    public function __construct(
        Content $content,
        private array $knownTypes = [],
        private ?ContentRepository $repo = null,
        private bool $isNew = false,
        private string $rawBlocksJson = '',
        private array $schemas = []
    ) {
        parent::__construct($content);
    }

    /** The document's blueprint, if any — only used to name errors by slot label. */
    private ?Blueprint $blueprint = null;

    public function useBlueprint(?Blueprint $blueprint): void
    {
        $this->blueprint = $blueprint;
    }

    /** The asset store's check of `document` fields (media-picker P2b); null = shape only. */
    private ?DocumentReferences $documents = null;

    /** @var array<int, mixed> the blocks as saved before this post */
    private array $storedBlocks = [];

    /**
     * Check every document reference that is NEW IN ITS AREA against the asset store
     * ({@see DocumentReferences::refusal()}); `$storedBlocks` are the blocks as saved before
     * this post. An area is one slot of the blueprint, or the whole document without one
     * (CONTENT-AREA-FOLDER-001). The ids its stored block already names are not asked again, compared
     * as a set: rows in another order ask nothing, and a document that changed in the store since
     * never blocks the save of another block. An id known from ANOTHER area is new here.
     *
     * @param list<array<string, mixed>> $storedBlocks
     */
    public function useDocuments(?DocumentReferences $documents, array $storedBlocks): void
    {
        $this->documents    = $documents;
        $this->storedBlocks = $storedBlocks;
    }

    /** The check of one block's fields, with the area its documents belong to and the ids stored there. */
    private function checkerFor(array $block): BlockSchemaValidator
    {
        if ($this->documents === null) {
            return new BlockSchemaValidator();
        }
        $slot   = $this->blueprint === null ? null : (string)($block['key'] ?? '');
        $stored = $slot === null ? $this->storedBlocks : array_filter(
            $this->storedBlocks,
            static fn (mixed $one): bool => is_array($one) && (string)($one['key'] ?? '') === $slot
        );

        return new BlockSchemaValidator(
            $this->documents,
            BlockSchemaValidator::documentIds($stored, $this->schemas),
            ['slug' => $this->entity->getSlug(), 'slot' => $slot]
        );
    }

    /** @var list<string>|null the configured group keys; null = no group is checked (slot save, variant) */
    private ?array $groupKeys = null;

    /** The submitted group key — checked only when {@see self::useGroups()} was called. */
    private string $group = '';

    /**
     * The group the dialog submitted and the keys a save may store (`backendConfig['contentGroups']`,
     * Webseiten › Inhalte — owner 2026-12-09). The group is no field of the document (it is kept
     * per slug, {@see \Z77\Shared\Entities\ContentGroup}), so it is handed in here and checked with
     * the document's fields. `''` (no group) is always allowed; any other value must be one of the
     * keys, so a crafted body cannot invent a group (a typo would otherwise open a group of its own).
     *
     * @param list<string> $keys
     */
    public function useGroups(array $keys, string $group): void
    {
        $this->groupKeys = array_values(array_map('strval', $keys));
        $this->group     = $group;
    }

    /** The document's fields, then the group when one was handed in. */
    protected function executeValidation(?array $only = null): void
    {
        parent::executeValidation($only);
        if ($this->groupKeys !== null && ($only === null || in_array('group', $only, true))) {
            $this->validateGroup($this->group);
        }
    }

    public function validateGroup(string $group): void
    {
        if ($this->groupKeys === null || $group === '' || in_array($group, $this->groupKeys, true)) {
            return;
        }
        $this->addFieldError('group', 'Diese Gruppe gibt es nicht.');
    }

    public function validateSlug(string $slug): void
    {
        $this->validate('slug', 'Slug', $slug)->notEmpty()->isUrl();

        if (!$this->isNew || $this->repo === null || $this->hasFieldError('slug')) {
            return;
        }
        if ($this->repo->findBySlug($slug, $this->entity->getLanguage()) !== null) {
            $this->addFieldError('slug', 'Slug + Sprache sind bereits vergeben');
        }
    }

    public function validateLanguage(string $language): void
    {
        $this->validate('language', 'Sprache', $language)->notEmpty()->isAlphaAscii();
    }

    public function validateTitle(string $title): void
    {
        $this->validate('title', 'Titel', $title)->notEmpty()->maxLength(120);
    }

    /** @var array<int, list<string|array<string, mixed>>> */
    private array $blockFaults = [];

    /**
     * Where the `blocks` error stands: block index ⇒ its faults, as `partials/blockEditor` takes
     * them (`faults`). Empty when the error names no block — a validator that only adds a text
     * to `blocks` keeps working, its text stands above the blocks.
     *
     * @return array<int, list<string|array<string, mixed>>>
     */
    public function blockFaults(): array
    {
        return $this->blockFaults;
    }

    public function validateBlocks(mixed $blocks): void
    {
        $this->blockFaults = [];
        // The raw editor string only tells whether the post was valid JSON (the
        // entity turns invalid JSON into []). The blocks checked are the entity's —
        // for a blueprint document that is the slot-enforced list, not the post.
        if ($this->rawBlocksJson !== '' && !is_array(json_decode($this->rawBlocksJson, true))) {
            $this->addFieldError('blocks', 'Blöcke müssen gültiges JSON sein (ein Array von Block-Objekten).');
            return;
        }

        if (!is_array($blocks)) {
            $this->addFieldError('blocks', 'Blöcke müssen ein Array sein.');
            return;
        }

        foreach (array_values($blocks) as $i => $block) {
            if (!is_array($block) || !isset($block['type']) || !is_string($block['type'])) {
                $this->addFieldError('blocks', 'Block #' . ($i + 1) . ' hat keinen gültigen «type».');
                $this->blockFaults[$i][] = 'Kein gültiger «type».';
                return;
            }
            if ($this->knownTypes !== [] && !in_array($block['type'], $this->knownTypes, true)) {
                $this->addFieldError(
                    'blocks',
                    'Unbekannter Block-Typ «' . $block['type'] . '» (erlaubt: ' . implode(', ', $this->knownTypes) . ').'
                );
                $this->blockFaults[$i][] = 'Unbekannter Block-Typ.';
                return;
            }
        }

        $this->validateBlockFields(array_values($blocks));
    }

    /** Field values against each type's schema; all messages in one `blocks` error. */
    private function validateBlockFields(array $blocks): void
    {
        if ($this->schemas === []) {
            return;
        }

        $messages = [];
        foreach ($blocks as $i => $block) {
            $type = (string)$block['type'];
            if (!isset($this->schemas[$type])) {
                continue;
            }
            $slot    = $this->blueprint?->slot((string)($block['key'] ?? ''));
            $context = $slot !== null ? $slot['label'] : 'Block #' . ($i + 1) . ' (' . $type . ')';
            foreach ($this->checkerFor($block)->faults($block, $this->schemas[$type]) as $fault) {
                $messages[]              = $context . ': ' . $fault['text'];
                $this->blockFaults[$i][] = $fault;
            }
        }

        if ($messages !== []) {
            $this->addFieldError('blocks', implode(' · ', $messages));
        }
    }
}
