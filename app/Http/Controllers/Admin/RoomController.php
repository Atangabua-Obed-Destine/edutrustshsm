<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AuthorizesModule;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

class RoomController extends Controller implements HasMiddleware
{
    use AuthorizesModule;

    protected static string $access = 'classroom';

    public function index()
    {
        $rooms = Room::orderBy('name')->get();

        return view('admin.rooms.index', ['rooms' => $rooms, 'kinds' => self::KINDS]);
    }

    /** The kinds of room: what the column keeps, and its name on the screen. */
    public const KINDS = ['classroom' => 'Classroom', 'lab' => 'Laboratory', 'computer_lab' => 'Computer Lab', 'library' => 'Library',
        'workshop' => 'Workshop', 'hall' => 'Hall', 'office' => 'Office', 'other' => 'Other'];

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'           => ['required', 'string', 'max:100', 'unique:rooms,name'],
            'building_floor' => ['nullable', 'string', 'max:150'],
            'capacity'       => ['nullable', 'integer', 'min:1', 'max:9999'],
            'type'           => ['nullable', \Illuminate\Validation\Rule::in(array_keys(self::KINDS))],
        ]);

        // What was left empty takes what the box stands for: a classroom of 60.
        Room::create(array_filter($validated, fn ($v) => $v !== null) + ['is_active' => true]);

        return redirect()->route('admin.rooms.index')->with('success', __('Classroom added successfully.'));
    }

    public function update(Request $request, Room $room)
    {
        $validated = $request->validate([
            'name'           => ['required', 'string', 'max:100', 'unique:rooms,name,' . $room->id],
            'building_floor' => ['nullable', 'string', 'max:150'],
            'capacity'       => ['nullable', 'integer', 'min:1', 'max:9999'],
            'type'           => ['nullable', \Illuminate\Validation\Rule::in(array_keys(self::KINDS))],
            'is_active'      => ['required', 'boolean'],
        ]);

        // Emptied, the size and the kind stay what they were.
        foreach (['capacity', 'type'] as $box) {
            if (! isset($validated[$box])) {
                unset($validated[$box]);
            }
        }
        $room->update($validated);

        return redirect()->route('admin.rooms.index')->with('success', __('Classroom updated successfully.'));
    }

    public function destroy(Room $room)
    {
        $room->delete();

        return redirect()->route('admin.rooms.index')->with('success', __('Classroom deleted.'));
    }
}
