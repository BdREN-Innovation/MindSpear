<?php

namespace App\Deck\Authoring;

use App\Deck\Exceptions\DeckException;
use App\Deck\Http\Resources\DeckPresenter;
use App\Deck\Slides\Types\Content\ContentSlideType;
use App\Models\Deck\Deck;
use App\Models\User;
use App\Modules\FileLibrary\Services\FileStorageService;
use App\Modules\Sso\Services\PlanLimits;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deck-level authoring (plan §2.1): create, list, update, soft delete and
 * duplicate, plus sharing: public decks are listed in Discover and any
 * signed-in user can copy one into their library. Product-neutral; the
 * controller passes the route's product. Every way to a new deck (create,
 * duplicate, copy from Discover) is held to the owner's BDREN plan (`decks`).
 */
class DeckAuthoringService
{
    /** Slide type every new deck starts with (plan §2.1). */
    public const FIRST_SLIDE_TYPE = 'qr_code';

    public const MAX_TITLE = 255;

    public const COPY_PREFIX = 'Copy of ';

    public const SORTS = ['updated' => 'updated_at', 'created' => 'created_at', 'title' => 'title'];

    /** Discover sorts: SORTS plus `popular` (most copied first). */
    public const PUBLIC_SORTS = self::SORTS + ['popular' => 'copies_count'];

    public const DEFAULT_PER_PAGE = 20;

    public function __construct(
        private readonly SlideAuthoringService $slides,
        private readonly SlideInput $input,
        private readonly FileStorageService $files,
        private readonly PlanLimits $plan,
    ) {}

    /** A new deck holding one qr_code slide (position 1), settings filled with defaults. */
    public function create(User $owner, string $product, array $data): Deck
    {
        $this->plan->assertCanCreateDeck($owner);

        return DB::transaction(function () use ($owner, $product, $data) {
            $deck = Deck::create([
                'owner_id' => $owner->id,
                'product' => $product,
                'title' => self::title($data['title'] ?? null) ?? 'Untitled ' . $product,
                'description' => $data['description'] ?? null,
                'settings' => DeckSettings::normalise([], $data['settings'] ?? [], $product),
                'visibility' => $data['visibility'] ?? Deck::VISIBILITY_PRIVATE,
            ]);

            try {
                $type = $this->input->supportedType($product, self::FIRST_SLIDE_TYPE);
            } catch (DeckException) {
                return $deck;
            }

            $this->slides->create($deck, $type, 1);

            return $deck;
        });
    }

    /**
     * $owner's decks of $product, newest change first by default.
     *
     * @param  array{search?:?string, sort?:?string, direction?:?string, per_page?:?int}  $filters
     */
    public function paginate(User $owner, string $product, array $filters): LengthAwarePaginator
    {
        $query = DeckPresenter::forSummary(Deck::query()->ownedBy($owner)->forProduct($product));

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where('decks.title', 'ILIKE', '%' . addcslashes($search, '%_\\') . '%');
        }

        $column = self::SORTS[$filters['sort'] ?? 'updated'] ?? 'updated_at';
        $direction = ($filters['direction'] ?? ($column === 'title' ? 'asc' : 'desc')) === 'asc' ? 'asc' : 'desc';

        return $query
            ->orderBy("decks.{$column}", $direction)
            ->orderBy('decks.id', $direction)
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE))
            ->withQueryString();
    }

    /**
     * Everyone's public decks of $product (Discover), newest change first by
     * default; `popular` puts the most copied first.
     *
     * @param  array{search?:?string, sort?:?string, direction?:?string, per_page?:?int}  $filters
     */
    public function paginatePublic(string $product, array $filters): LengthAwarePaginator
    {
        $query = DeckPresenter::forPublic(Deck::query()->public()->forProduct($product));

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(fn ($q) => $q->where('decks.title', 'ILIKE', $like)->orWhere('decks.description', 'ILIKE', $like));
        }

        $sort = $filters['sort'] ?? 'updated';
        $column = self::PUBLIC_SORTS[$sort] ?? 'updated_at';
        $direction = ($filters['direction'] ?? ($column === 'title' ? 'asc' : 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($column === 'copies_count' ? $column : "decks.{$column}", $direction);
        if ($column === 'copies_count') {
            $query->orderBy('decks.updated_at', 'desc');
        }

        return $query
            ->orderBy('decks.id', $direction)
            ->paginate((int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE))
            ->withQueryString();
    }

    /**
     * title / description / settings. Settings merge onto the stored ones as
     * they are now: the deck row is re-read FOR UPDATE, so overlapping
     * partial PATCHes both land.
     */
    public function update(Deck $deck, array $data): Deck
    {
        return DB::transaction(function () use ($deck, $data) {
            $fresh = Deck::query()->whereKey($deck->id)->lockForUpdate()->first();
            if ($fresh === null) {
                throw DeckException::notFound('Deck not found.');
            }

            $changes = [];

            if (array_key_exists('title', $data)) {
                $changes['title'] = self::title($data['title']) ?? $fresh->title;
            }

            if (array_key_exists('description', $data)) {
                $changes['description'] = $data['description'];
            }

            if (array_key_exists('settings', $data)) {
                $changes['settings'] = DeckSettings::normalise($fresh->settings, (array) $data['settings'], $fresh->product);
            }

            if (array_key_exists('visibility', $data)) {
                $changes['visibility'] = $data['visibility'];
            }

            if ($changes !== []) {
                $fresh->fill($changes)->save();
            }

            return $fresh->setRelations($deck->getRelations());
        });
    }

    /** Soft delete. Slides, sessions and My Files media are left alone. */
    public function delete(Deck $deck): void
    {
        $deck->delete();
    }

    /**
     * A full copy for the same owner: "Copy of …", private, unpublished,
     * every live slide (renumbered 1..n) with its options. *_file_id
     * references are copied as-is: no new files, no extra quota (plan §1.9).
     */
    public function duplicate(Deck $deck): Deck
    {
        if ($deck->owner) {
            $this->plan->assertCanCreateDeck($deck->owner);
        }

        return DB::transaction(function () use ($deck) {
            SlidePositions::lock($deck);
            $slides = $deck->slides()->with('options')->get();

            return $this->copyInto($deck, $slides, $deck->owner_id, self::COPY_PREFIX . $deck->title, null, []);
        });
    }

    /**
     * Copies a public deck (Discover) into $user's library: same title,
     * private, `source_deck_id` set. Its images become $user's own My Files
     * rows on the same stored bytes (FileStorageService::adopt), so the copy
     * keeps working whatever the source owner later does with theirs; they
     * count towards $user's quota (422 quota_exceeded, nothing copied, when
     * they do not fit). Copying your own deck is a duplicate().
     */
    public function copyFromPublic(Deck $deck, User $user): Deck
    {
        if ((int) $deck->owner_id === (int) $user->id) {
            return $this->duplicate($deck);
        }
        $this->plan->assertCanCreateDeck($user);

        return DB::transaction(function () use ($deck, $user) {
            SlidePositions::lock($deck);
            $slides = $deck->slides()->with(['mediaFile', 'options.imageFile'])->get();

            $files = $this->files->adopt($user, [
                $deck->cover_file_id ? $deck->coverFile : null,
                ...$slides->map(fn ($slide) => $slide->media_file_id ? $slide->mediaFile : null),
                ...$slides->flatMap(fn ($slide) => $slide->options->map(fn ($option) => $option->image_file_id ? $option->imageFile : null)),
            ]);

            return $this->copyInto($deck, $slides, $user->id, $deck->title, $deck->id, $files);
        });
    }

    /**
     * The new deck for duplicate() / copyFromPublic(), $files mapping the
     * source's My Files ids to the copy's.
     *
     * @param  Collection<int, \App\Models\Deck\Slide>  $slides  the source's live slides, options loaded
     * @param  array<int, int>  $files
     */
    private function copyInto(Deck $deck, Collection $slides, int $ownerId, string $title, ?int $sourceDeckId, array $files): Deck
    {
        SlideAuthoringService::assertSlideCount($slides->count());

        $cover = $deck->cover_file_id === null ? null : ($files[(int) $deck->cover_file_id] ?? (int) $deck->cover_file_id);

        $copy = Deck::create([
            'owner_id' => $ownerId,
            'product' => $deck->product,
            'title' => mb_substr($title, 0, self::MAX_TITLE),
            'description' => $deck->description,
            'cover_file_id' => $cover,
            'settings' => DeckSettings::normalise($deck->settings, [], $deck->product),
            'visibility' => Deck::VISIBILITY_PRIVATE,
            'source_deck_id' => $sourceDeckId,
        ]);

        $position = 0;
        foreach ($slides as $slide) {
            $this->slides->copy($slide, $copy->id, ++$position, $files);
        }

        return $copy;
    }

    /** Single-line title, or null when blank. */
    private static function title(?string $title): ?string
    {
        if ($title === null) {
            return null;
        }

        $clean = mb_substr(ContentSlideType::sanitize($title), 0, self::MAX_TITLE);

        return $clean === '' ? null : $clean;
    }
}
