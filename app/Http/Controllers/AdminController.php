<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\User;
use Carbon\Carbon;
use App\Models\CompanyComment;
use Illuminate\Support\Facades\Schema;


class AdminController extends Controller
{
    /**
     * Show admin dashboard with all registered companies.
     */
    public function dashboard(Request $request)
    {
        // Get search and filter parameters
        $search = $request->input('search');
        $status = $request->input('status');
        
        // Base query for companies (with per-company branch totals when available)
        $query = Company::query();
        if (Schema::hasTable('branches')) {
            $query->withCount('branches');
        }
        
        // Apply search if provided - search across all columns
        if ($search && !empty($search)) {
            $query->where(function($q) use ($search) {
                $q->where('company_name', 'LIKE', "%{$search}%")
                  ->orWhere('owner_name', 'LIKE', "%{$search}%")
                  ->orWhere('email', 'LIKE', "%{$search}%")
                  ->orWhere('phone', 'LIKE', "%{$search}%")
                  ->orWhere('package', 'LIKE', "%{$search}%")
                  ->orWhere('region', 'LIKE', "%{$search}%");
            });
        }
        
        // Apply status filter
        if ($status && $status != 'all') {
            switch($status) {
                case 'verified':
                    $query->where('is_verified', true);
                    break;
                case 'pending':
                    $query->where('is_verified', false);
                    break;
                case 'approved':
                    $query->where('is_user_approved', true);
                    break;
                case 'free_trial':
                    $query->where('package', 'Free Trial 14 days');
                    break;
                case 'active_package':
                    $query->whereNotNull('package_end')
                          ->where('package_end', '>=', Carbon::now());
                    break;
                case 'expired_package':
                    $query->whereNotNull('package_end')
                          ->where('package_end', '<', Carbon::now());
                    break;
            }
        }
        
        // Get paginated results (this will respect all filters)
        $companies = $query->latest()->paginate(10);
        
        // Preserve search and status in pagination links
        $companies->appends([
            'search' => $search,
            'status' => $status
        ]);
        
        // Calculate summary statistics from ALL companies (not filtered)
        $totalCompanies = Company::count();
        $verifiedCompanies = Company::where('is_verified', true)->count();
        $approvedUsers = Company::where('is_user_approved', true)->count();
        $activePackages = Company::whereNotNull('package_end')
            ->where('package_end', '>=', Carbon::now())
            ->count();
        $expiredPackages = Company::whereNotNull('package_end')
            ->where('package_end', '<', Carbon::now())
            ->count();
        $freeTrialCompanies = Company::where('package', 'Free Trial 14 days')->count();

        return view('admin.dashboard', compact(
            'companies', 
            'totalCompanies',
            'verifiedCompanies',
            'approvedUsers',
            'activePackages',
            'expiredPackages',
            'freeTrialCompanies',
            'search',
            'status'
        ));
    }

    public function makampuni(Request $request)
    {
        return $this->dashboard($request);
    }

    /**
     * Approve the boss user connected to a company.
     */
    public function approveUser($id)
    {
        $company = Company::findOrFail($id);

        // Approve company user
        $company->is_user_approved = true;
        $company->save();

        // Approve main user (boss)
        $user = User::where('company_id', $company->id)->first();
        if ($user) {
            $user->is_approved = true;
            $user->save();
        }

        return redirect()->back()->with('success', 'Mtumiaji ameidhinishwa kikamilifu!');
    }

    /**
     * Set package and time for a company with pricing
     */
    public function setPackageTime(Request $request, $id)
    {
        $request->validate([
            'package' => 'required|string|in:Free Trial 14 days,30 days,180 days,366 days',
            'start_date' => 'required|date'
        ]);

        $company = Company::findOrFail($id);
        
        $package = $request->package;
        $start_date = Carbon::parse($request->start_date);

        // Define package prices
        $prices = [
            'Free Trial 14 days' => 0,
            '30 days' => 15000,
            '180 days' => 75000,
            '366 days' => 150000
        ];

        // Determine end date based on package
        switch($package){
            case 'Free Trial 14 days':
                $end_date = $start_date->copy()->addDays(14);
                break;
            case '30 days':
                $end_date = $start_date->copy()->addDays(30);
                break;
            case '180 days':
                $end_date = $start_date->copy()->addDays(180);
                break;
            case '366 days':
                $end_date = $start_date->copy()->addDays(366);
                break;
            default:
                $end_date = $start_date;
        }

        // Save package details
        $company->package = $package;
        $company->package_start = $start_date;
        $company->package_end = $end_date;
        $company->save();

        $priceMessage = $package !== 'Free Trial 14 days' 
            ? " (Bei: TZS " . number_format($prices[$package]) . ")" 
            : "";
        
        $discountMessage = "";
        if ($package === '180 days') {
            $discountMessage = " Umepata punguzo la TZS 15,000!";
        } elseif ($package === '366 days') {
            $discountMessage = " Umepata punguzo la TZS 30,000!";
        }

        return redirect()->back()->with('success', 
            "Kifurushi cha {$company->company_name} kimewekwa: {$package}{$priceMessage}.{$discountMessage}"
        );
    }
    
    /**
     * Verify the company.
     */
    public function verifyCompany($id)
    {
        $company = Company::findOrFail($id);

        // Mark company as verified
        $company->is_verified = true;
        $company->save();

        return redirect()->back()->with('success', 'Kampuni imeidhinishwa kikamilifu!');
    }

    /**
     * One-Click Full Approval:
     * Verify company AND approve its user.
     */
    public function approveAll($id)
    {
        $company = Company::findOrFail($id);

        // Approve company
        $company->is_verified = true;
        $company->is_user_approved = true;
        $company->save();

        // Approve user connected to company
        $user = User::where('company_id', $company->id)->first();
        if ($user) {
            $user->is_approved = true;
            $user->save();
        }

        return redirect()->back()->with('success', 'Kampuni na mtumiaji vimeidhinishwa kikamilifu!');
    }

    /**
     * Delete a company.
     */
    public function destroyCompany($id)
    {
        $company = Company::findOrFail($id);
        
        // Delete associated user first (if needed)
        $user = User::where('company_id', $company->id)->first();
        if ($user) {
            $user->delete();
        }
        
        $company->delete();

        return redirect()->back()->with('success', 'Kampuni imefutwa kikamilifu!');
    }

    /**
     * Show change password form.
     */
    public function showChangePassword()
    {
        return view('admin.change-password');
    }

    /**
     * Update admin password.
     */
    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'new_password' => 'required|confirmed|min:6',
        ]);

        $admin = Auth::user();

        // Check current password
        if (!Hash::check($request->current_password, $admin->password)) {
            return back()->withErrors(['current_password' => 'Current password is incorrect']);
        }

        // Update password
        $admin->password = Hash::make($request->new_password);
        $admin->save();

        return back()->with('success', 'Password changed successfully!');
    }

    /**
     * Show company details.
     */
    public function showCompany($id)
    {
        $company = Company::findOrFail($id);
        return view('admin.companies.show', compact('company'));
    }

    /**
     * Get companies with expired packages.
     */
    public function expiredPackages()
    {
        $expiredCompanies = Company::where('package_end', '<', Carbon::now())
            ->latest()
            ->paginate(10);

        return view('admin.expired-packages', compact('expiredCompanies'));
    }

    /**
     * Get companies with active packages.
     */
    public function activePackages()
    {
        $activeCompanies = Company::where('package_end', '>=', Carbon::now())
            ->latest()
            ->paginate(10);

        return view('admin.active-packages', compact('activeCompanies'));
    }


/**
 * Add a comment to a company
 */
public function addComment(Request $request, $id)
{
    $request->validate([
        'comment' => 'required|string|min:2|max:1000'
    ]);
    
    $company = Company::findOrFail($id);
    
    // Create comment using the logged-in admin user
    $comment = new CompanyComment();
    $comment->company_id = $company->id;
    $comment->user_id = Auth::id(); // This will be the admin user
    $comment->comment = $request->comment;
    $comment->save();
    
    return redirect()->back()->with('success', 'Maoni yameongezwa kikamilifu!');
}

/**
 * Delete a comment
 */
public function deleteComment($id)
{
    $comment = CompanyComment::findOrFail($id);
    
    // Check if the current admin owns this comment
    if (Auth::id() !== $comment->user_id) {
        return redirect()->back()->with('error', 'Huna ruhusa ya kufuta maoni haya!');
    }
    
    $comment->delete();
    
    return redirect()->back()->with('success', 'Maoni yamefutwa kikamilifu!');
}
}