<?php

declare(strict_types=1);

namespace OCA\TeamHub\Service;

use OCA\TeamHub\Db\BuildingMapper;
use OCA\TeamHub\Db\FloorMapper;
use OCA\TeamHub\Db\RoomMapper;

/**
 * Every room on the instance with its floor and building names, read in
 * three queries (v4.21.46, DESIGN §2.309).
 *
 * One reader for "where is room N": Today's Where you work card and its
 * colleague matching (`MyWorkWorkplaceService`), and the team's People tab
 * (`PresenceTeamService`), which shows the place a member picked.
 */
class PresencePlaceIndex {

    public function __construct(
        private RoomMapper $rooms,
        private FloorMapper $floors,
        private BuildingMapper $buildings,
    ) {
    }

    /**
     * `rooms`: room id => building id, building, floor and room names.
     * `only`: the one building when the instance has exactly one, else null.
     *
     * @return array{rooms: array<int,array{buildingId:int,building:string,floor:string,room:string}>, only: ?array{id:int,name:string}}
     */
    public function index(): array {
        $buildings = [];
        foreach ($this->buildings->findAll() as $b) {
            $buildings[$b->getId()] = $b->getName();
        }
        $floors = [];
        foreach ($this->floors->findAll() as $f) {
            $floors[$f->getId()] = ['buildingId' => $f->getBuildingId(), 'name' => $f->getName()];
        }
        $rooms = [];
        foreach ($this->rooms->findAll() as $r) {
            $floor = $floors[$r->getFloorId()] ?? null;
            $bid   = (int)($floor['buildingId'] ?? 0);
            $rooms[$r->getId()] = [
                'buildingId' => $bid,
                'building'   => (string)($buildings[$bid] ?? ''),
                'floor'      => (string)($floor['name'] ?? ''),
                'room'       => (string)$r->getName(),
            ];
        }
        $only = null;
        if (count($buildings) === 1) {
            $only = ['id' => (int)array_key_first($buildings), 'name' => (string)reset($buildings)];
        }
        return ['rooms' => $rooms, 'only' => $only];
    }

    /**
     * The place of one room as `{ building, floor, room }`, or null when the
     * room is unknown (deleted since it was picked).
     *
     * @param array{rooms: array<int,array<string,mixed>>} $index from index()
     * @return array{building:string,floor:string,room:string}|null
     */
    public static function placeOf(array $index, ?int $roomId): ?array {
        if ($roomId === null) {
            return null;
        }
        $room = $index['rooms'][$roomId] ?? null;
        if ($room === null) {
            return null;
        }
        return [
            'building' => (string)$room['building'],
            'floor'    => (string)$room['floor'],
            'room'     => (string)$room['room'],
        ];
    }
}
