<?php
require_once __DIR__ . '/../repositories/TaggableRepository.php';

class TaggableService {
    private TaggableRepository $taggableRepository;
    public function __construct($db) { $this->taggableRepository = new TaggableRepository($db); }

    public function getTagsForTaggable(string $taggable_type, string $taggable_id): array {
        return $this->taggableRepository->findTagsByTaggable($taggable_type, $taggable_id);
    }

    public function syncTags(string $taggable_type, string $taggable_id, array $tag_ids): bool {
        return $this->taggableRepository->syncTags($taggable_type, $taggable_id, $tag_ids);
    }
}
?>