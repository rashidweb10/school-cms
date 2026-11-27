<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Models\Company;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class CompanyController extends Controller
{
    protected $moduleName;

    public function __construct()
    {
        //Module Name
        $this->moduleName = 'Schools';
        view()->share('moduleName', $this->moduleName);
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        // Get the search parameter from the request
        $company = request()->input('company');

        // Start building the query
        $query = Company::with('meta');

        // Filter by company_id if authenticated user has one, otherwise, return all companies
        if (auth()->user()->company_id) {
            $query->where('id', auth()->user()->company_id);
        }

        // If company term is provided, apply the company condition
        if ($company) {
            $query->where('id', $company);
        }

        // Execute the query and get the results
        $pageData = $query->get();

        // Get dropdown data
        $companyList = getCompanyList();
        return view('backend.companies.index', compact('pageData', 'companyList'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $query = Company::with('meta');

        if (auth()->user()->company_id) {
            $query->where('id', auth()->user()->company_id);
        }

        $pageData = $query->findOrFail($id);

        return view('backend.companies.edit', compact('pageData'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $request->validate([
            'meta.footer_pdfs' => 'sometimes|array',
            'meta.footer_pdfs.title' => 'sometimes|array',
            'meta.footer_pdfs.title.*' => 'required|string|max:200',
            // 'meta.footer_pdfs.file' => 'sometimes|array',
            // 'meta.footer_pdfs.file.*' => 'nullable|integer',
            // 'meta.footer_pdfs.url' => 'sometimes|array',
            // 'meta.footer_pdfs.url.*' => 'nullable|url|max:2048',
        ]);

        $pdfTitles = array_values($request->input('meta.footer_pdfs.title', []));
        $pdfFileIds = array_values($request->input('meta.footer_pdfs.file', []));
        $pdfUrls = array_values($request->input('meta.footer_pdfs.url', []));

        if (count($pdfTitles) !== count($pdfFileIds) || count($pdfTitles) !== count($pdfUrls)) {
            throw ValidationException::withMessages([
                'meta.footer_pdfs' => 'Each footer link must have a title and a URL or PDF file.',
            ]);
        }

        $selectedFileIds = array_values(array_filter($pdfFileIds, fn ($fileId) => $fileId !== null && $fileId !== ''));

        if ($selectedFileIds) {
            $uploadsQuery = Upload::whereIn('id', array_map('intval', $selectedFileIds));

            if (auth()->user()->role_id != 1) {
                $uploadsQuery->whereIn('user_id', [auth()->id(), 1]);
            }

            $uploads = $uploadsQuery->get(['id', 'extension']);
            $uniqueFileIds = array_unique(array_map('intval', $selectedFileIds));

            if (
                $uploads->count() !== count($uniqueFileIds)
                || $uploads->contains(fn ($upload) => strtolower($upload->extension ?? '') !== 'pdf')
            ) {
                throw ValidationException::withMessages([
                    'meta.footer_pdfs' => 'Please choose a valid PDF file for each footer link.',
                ]);
            }
        }

        $footerPdfs = [];
        foreach ($pdfTitles as $index => $title) {
            $url = trim((string) ($pdfUrls[$index] ?? ''));
            $fileId = $pdfFileIds[$index] ?? null;

            if ($url === '' && ($fileId === null || $fileId === '')) {
                throw ValidationException::withMessages([
                    'meta.footer_pdfs' => 'Each footer link must have a URL or PDF file.',
                ]);
            }

            $footerPdfs[] = [
                'title' => trim($title),
                'file' => ($fileId === null || $fileId === '') ? null : (int) $fileId,
                'url' => $url !== '' ? $url : null,
            ];
        }

        try {     
            $company = Company::findOrFail($id);
        
            // Update main company fields
            $company->name = $request->input('name');
            $company->logo = $request->input('logo');
            $company->email = $request->input('email');
            $company->phone = $request->input('phone');
            $company->address = $request->input('address');
            $company->website = $request->input('website');
            $company->google_map = $request->input('google_map');
            $company->meta_title = $request->input('meta_title');
            $company->meta_description = $request->input('meta_description');
            $company->save();
        
            // Handle meta fields
            $metaFields = $request->input('meta', []); // Get all meta fields from the request

            foreach ($metaFields as $key => $value) {
                if ($key === 'footer_pdfs') {
                    continue;
                }

                // Check if the meta key exists for the current company
                $existingMeta = $company->meta()->where('meta_key', $key)->first();
            
                if ($existingMeta) {
                    // If the meta key exists, update it regardless of $value being empty
                    $existingMeta->update(['meta_value' => $value]);
                } else {
                    // If the meta key does not exist, create a new record only if $value is not empty
                    if ($value !== null && $value !== '') {
                        $company->meta()->create([
                            'meta_key' => $key,
                            'meta_value' => $value
                        ]);
                    }
                }
            }            

            if ($footerPdfs) {
                $company->meta()->updateOrCreate(
                    ['meta_key' => 'footer_pdfs'],
                    ['meta_value' => json_encode($footerPdfs)]
                );
            } else {
                $company->meta()->where('meta_key', 'footer_pdfs')->delete();
            }

            return redirect()->route('companies.edit', $company->id)->with('success', 'Company details updated successfully!');

        } catch (\Exception $e) {
            // Log the error message with a detailed stack trace
            Log::error('Error updating company details for company ID ' . $id, [
                'error_message' => $e->getMessage(),
                'stack_trace' => $e->getTraceAsString(),
            ]);
    
            // Optionally, return a failure message to the user
            return redirect()->route('companies.edit', $id)->with('error', 'There was an error updating the company details.');
        }
    }
    
    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    /**
     * Show update password form.
     */
    public function editPassword(string $id = "")
    {
        return view('backend.companies.update_password', compact('id'));
    }   
    
    public function updatePassword(Request $request)
    {
        $request->validate([
            'password' => 'required|string|min:6|confirmed',
        ]);

        try {
            $user = User::where('id', $request->user_id)->first();

            if ($user) {
                $user->password = \Hash::make($request->password);
                $user->save();
            }

            return response()->json(['status' => true, 'notification' => 'Password updated successfully!']);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'notification' => 'There was an error updating the password.']);
        }
    }    
}
