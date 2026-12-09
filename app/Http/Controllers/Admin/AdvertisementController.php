<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Advertisement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class AdvertisementController extends Controller
{
    public function index()
    {
        $advertisements = Advertisement::with('creator')
            ->orderByDesc('sort_order')
            ->latest()
            ->paginate(20);

        return view('admin.advertisements.index', compact('advertisements'));
    }

    public function create()
    {
        return view('admin.advertisements.form', [
            'advertisement' => new Advertisement(['is_active' => true, 'show_popup' => true]),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(true));

        $path = $request->file('image')->store('advertisements', 'public');

        $ad = Advertisement::create(array_merge($this->dataFrom($request, $validated), [
            'image_path'      => $path,
            'image_mime_type' => $request->file('image')->getMimeType(),
            'image_size'      => $request->file('image')->getSize(),
            'created_by'      => Auth::id(),
        ]));

        return redirect()->route('admin.advertisements.index')
            ->with('success', 'Tangazo limechapishwa kikamilifu!');
    }

    public function edit($id)
    {
        $advertisement = Advertisement::findOrFail($id);
        return view('admin.advertisements.form', compact('advertisement'));
    }

    public function update(Request $request, $id)
    {
        $advertisement = Advertisement::findOrFail($id);
        $validated = $request->validate($this->rules(false));

        $data = $this->dataFrom($request, $validated);

        if ($request->hasFile('image')) {
            if ($advertisement->image_path) {
                Storage::disk('public')->delete($advertisement->image_path);
            }
            $data['image_path']      = $request->file('image')->store('advertisements', 'public');
            $data['image_mime_type'] = $request->file('image')->getMimeType();
            $data['image_size']      = $request->file('image')->getSize();
        }

        $advertisement->update($data);

        return redirect()->route('admin.advertisements.index')
            ->with('success', 'Tangazo limesasishwa!');
    }

    public function destroy($id)
    {
        $advertisement = Advertisement::findOrFail($id);
        if ($advertisement->image_path) {
            Storage::disk('public')->delete($advertisement->image_path);
        }
        $advertisement->delete();

        return redirect()->route('admin.advertisements.index')
            ->with('success', 'Tangazo limefutwa!');
    }

    private function rules(bool $creating): array
    {
        // Posters are 1080px (min 1080×1080) images.
        $image = ($creating ? 'required|' : 'nullable|') . 'image|max:5120|dimensions:min_width=1080,min_height=1080';

        return [
            'title'      => 'nullable|string|max:255',
            'caption'    => 'required|string|max:5000',
            'image'      => $image,
            'link_url'   => 'nullable|url|max:500',
            'is_active'  => 'nullable|boolean',
            'show_popup' => 'nullable|boolean',
            'starts_at'  => 'nullable|date',
            'ends_at'    => 'nullable|date|after_or_equal:starts_at',
            'sort_order' => 'nullable|integer|min:0',
        ];
    }

    private function dataFrom(Request $request, array $validated): array
    {
        return [
            'title'      => $validated['title'] ?? null,
            'caption'    => $validated['caption'],
            'link_url'   => $validated['link_url'] ?? null,
            'is_active'  => $request->has('is_active'),
            'show_popup' => $request->has('show_popup'),
            'starts_at'  => $validated['starts_at'] ?? null,
            'ends_at'    => $validated['ends_at'] ?? null,
            'sort_order' => $validated['sort_order'] ?? 0,
        ];
    }
}
