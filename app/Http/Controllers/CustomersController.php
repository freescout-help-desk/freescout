<?php

namespace App\Http\Controllers;

use App\Conversation;
use App\Customer;
use App\Email;
use Illuminate\Http\Request;
use Validator;

class CustomersController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Edit customer.
     */
    public function update(Request $request, $id)
    {
        $customer = Customer::findOrFail($id);

        $this->checkLimitVisibility($customer);

        $customer_emails = $customer->emails;
        if (count($customer_emails)) {
            foreach ($customer_emails as $row) {
                $emails[] = $row->email;
            }
        } else {
            $emails = [''];
        }

        return view('customers/update', ['customer' => $customer, 'emails' => $emails]);
    }

    /**
     * Save customer.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response
     */
    public function updateSave($id, Request $request)
    {
        $mb_ucfirst = function ($string) {
            return mb_strtoupper(mb_substr($string, 0, 1)).mb_strtolower(mb_substr($string, 1));
        };

        $customer = Customer::findOrFail($id);
        $flash_message = '';

        $this->checkLimitVisibility($customer);

        // First name or email must be specified
        $validator = Validator::make($request->all(), [
            'first_name' => 'nullable|string|max:255|required_without:emails.0',
            'last_name'  => 'nullable|string|max:255',
            'city'       => 'nullable|string|max:255',
            'state'      => 'nullable|string|max:255',
            'zip'        => 'nullable|string|max:12',
            'country'    => 'nullable|string|max:2',
            //'emails'     => 'array|required_without:first_name',
            //'emails.1'   => 'nullable|email|required_without:first_name',
            'emails.*'   => 'nullable|email|distinct|required_without:first_name',
            'photo_url'   => 'nullable|image|mimes:jpeg,png,jpg,gif',
        ]);
        $validator->setAttributeNames([
            'photo_url'   => __('Photo'),
            'emails.*'   => __('Email'),
        ]);

        // Photo
        $validator->after(function ($validator) use ($customer, $request) {
            if ($request->hasFile('photo_url')) {
                $path_url = $customer->savePhoto($request->file('photo_url')->getRealPath() ?: $request->file('photo_url')->getPathname(), $request->file('photo_url')->getMimeType());

                if ($path_url) {
                    $customer->photo_url = $path_url;
                } else {
                    $validator->errors()->add('photo_url', __('Error occurred processing the image. Make sure that PHP GD extension is enabled.'));
                }
            }
        });

        if ($validator->fails()) {
            return redirect()->route('customers.update', ['id' => $id])
                        ->withErrors($validator)
                        ->withInput();
        }

        // Sanitize emails the same way they are stored (Email::sanitizeEmail()),
        // otherwise raw values (for example, "victim"@example.com) do not match
        // the stored emails in the checks below and the visibility check is bypassed.
        $sanitized_emails = [];
        foreach ((array)$request->emails as $email) {
            $email = Email::sanitizeEmail($email);
            if ($email) {
                // Apply the same length limit as Customer::create() and Email model,
                // otherwise lookups below do not match the stored (truncated) email.
                $sanitized_emails[] = Email::sanitizeLength($email);
            }
        }
        $request->merge(['emails' => array_values(array_unique($sanitized_emails))]);

        $new_emails = [];
        $new_emails_change_customer = [];
        $removed_emails = [];

        // Detect new emails added
        $customer_emails = $customer->emails()->pluck('email')->toArray();
        foreach ($request->emails as $email) {
            if (!in_array($email, $customer_emails)) {
                $new_emails[] = $email;
            }
        }

        // If new email belongs to another customer, let user know about it in the flash message
        foreach ($new_emails as $new_email) {
            $email = Email::where('email', $new_email)->first();
            if ($email && $email->customer) {
                // Prevent pulling in an out-of-scope customer by attaching one
                // of that customer's emails to the current profile.
                if ($email->customer_id !== $customer->id) {
                    if (!$this->checkLimitVisibility($email->customer, true)) {
                        $validator->errors()->add('email', __('The specified email belongs to a customer from an inaccessible mailbox.'));
                        return redirect()->route('customers.update', ['id' => $id])
                                    ->withErrors($validator)
                                    ->withInput();
                    }
                }

                // If customer whose email is removed does not have first name and other emails
                // we have to create first name for this customer
                if (!$email->customer->first_name && count($email->customer->emails) == 1) {
                    if ($request->first_name) {
                        $email->customer->first_name = $request->first_name;
                    } elseif ($customer->first_name) {
                        $email->customer->first_name = $customer->first_name;
                    } else {
                        $email->customer->first_name = $mb_ucfirst($email->getNameFromEmail());
                    }
                    $email->customer->save();
                }

                $flash_message .= __('Email :tag_email_begin:email:tag_email_end has been moved from another customer:  :a_begin:customer:a_end.', [
                    'email'           => $email->email,
                    'tag_email_begin' => '<strong>',
                    'tag_email_end'   => '</strong>',
                    'customer'        => htmlspecialchars($email->customer->getFullName()),
                    'a_begin'         => '<strong><a href="'.$email->customer->url().'">',
                    'a_end'           => '</a></strong>',
                ]).' ';

                $new_emails_change_customer[] = $email;
            }
        }

        // Detect removed emails
        foreach ($customer_emails as $email) {
            if (!in_array($email, $request->emails)) {
                $removed_emails[] = $email;
            }
        }

        $request_data = $request->all();

        if (isset($request_data['photo_url'])) {
            unset($request_data['photo_url']);
        }
        $nonfillable_fields = [
            'channel',
        ];
        foreach ($nonfillable_fields as $field) {
            if (isset($request_data[$field])) {
                unset($request_data[$field]);
            }
        }

        $customer->setData($request_data);
        // Websites
        // if (!empty($request->websites)) {
        //     $customer->setWebsites($request->websites);
        // }
        $customer->save();

        $customer->syncEmails($request->emails);

        // Update customer_id in all conversations added to the current customer.
        foreach ($new_emails_change_customer as $new_email) {
            if ($new_email->customer_id) {
                // Previous customer may have other emails, their conversations should not be moved.
                $has_other_emails = Email::where('customer_id', $new_email->customer_id)->exists();

                $conversations_to_change_customer = Conversation::where('customer_id', $new_email->customer_id)
                    ->where(function ($query) use ($new_email, $has_other_emails) {
                        $query->where('customer_email', $new_email->email);
                        // Phone conversations may have no email, move them along with the last email.
                        if (!$has_other_emails) {
                            $query->orWhereNull('customer_email')
                                ->orWhere('customer_email', '');
                        }
                    })
                    ->get();
            } else {
                // This does not work for phone conversations.
                $conversations_to_change_customer = Conversation::where('customer_email', $new_email->email)->get();
            }
            foreach ($conversations_to_change_customer as $conversation) {
                // We have to pass user to create line item and let others know that customer has changed.
                // Conversation may be even in other mailbox where user does not have an access.
                $conversation->changeCustomer($new_email->email, $customer, auth()->user());
            }
        }

        // Update customer in conversations for emails removed from current customer.
        foreach ($removed_emails as $removed_email) {
            $email = Email::where('email', $removed_email)->first();
            if ($email) {
                $conversations = Conversation::where('customer_email', $email->email)->get();
                foreach ($conversations as $conversation) {
                    $conversation->changeCustomer($email->email, $email->customer, auth()->user());
                }
            }
        }

        \Eventy::action('customer.updated', $customer);

        $flash_message = __('Customer saved successfully.').' '.$flash_message;
        \Session::flash('flash_success_unescaped', $flash_message);
        
        \Session::flash('customer.updated', 1);

        return redirect()->route('customers.update', ['id' => $id]);
    }

    public function checkLimitVisibility($customer, $return_result = false)
    {
        $user = auth()->user();
        
        if (!$user->can('view', $customer)) {
            if (!$return_result) {
                \Helper::denyAccess();
            } else {
                return false;
            }
        }

        return true;
    }

    /**
     * View customer conversations.
     *
     * @param intg $id
     */
    public function conversations($id)
    {
        $customer = Customer::findOrFail($id);

        $this->checkLimitVisibility($customer);

        // "Cc" tab.
        $cc = !empty(request()->cc);

        $conversations = $customer->getProfileConversationsQuery(auth()->user(), $cc)
            ->paginate(Conversation::DEFAULT_LIST_SIZE);

        return view('customers/conversations', [
            'customer'      => $customer,
            'conversations' => $conversations,
            'cc'            => $cc,
        ]);
    }

    /**
     * Customers ajax search.
     */
    public function ajaxSearch(Request $request)
    {
        if ($request->search_by == 'company') {
            return $this->ajaxSearchCompanies($request);
        }

        $response = [
            'results'    => [],
            'pagination' => ['more' => false],
        ];

        $q = $request->q;

        $user = auth()->user();
        $limited_visibility = config('app.limit_user_customer_visibility') && !$user->isAdmin();

        $join_emails = false;
        if ($request->search_by == 'all' || $request->search_by == 'email' || $request->exclude_email) {
            $join_emails = true;
        }

        $select_list = ['customers.id', 'first_name', 'last_name'];
        if ($join_emails) {
            if ($limited_visibility) {
                // https://github.com/freescout-help-desk/freescout/issues/5032
                $select_list[] = \DB::raw('MAX('.\DB::getTablePrefix().'emails.email)');
            } else {
                $select_list[] = 'emails.email';
            }
        }
        if ($request->show_fields == 'phone') {
            $select_list[] = 'phones';
        }
        $customers_query = Customer::select($select_list);

        if ($join_emails) {
            // Allow to search customers without emails.
            if ($request->allow_non_emails) {
                $customers_query->leftJoin('emails', 'customers.id', '=', 'emails.customer_id');
            } else {
                $customers_query->join('emails', 'customers.id', '=', 'emails.customer_id');
            }
        }

        $customers_query->where(function ($query) use ($q, $request) {
            if ($request->search_by == 'all' || $request->search_by == 'email') {
                $query->where('emails.email', 'like', '%'.$q.'%');
            }
            if ($request->search_by == 'all' || $request->search_by == 'name') {
                $query->orWhere('first_name', 'like', '%'.$q.'%')
                    ->orWhere('last_name', 'like', '%'.$q.'%')
                    ->orWhere(\Helper::isPgSql() ? \DB::raw('(first_name || \' \' || last_name)') : \DB::raw('CONCAT(first_name, " ", last_name)'), 'like', '%'.$q.'%');
            }
            if ($request->search_by == 'phone') {
                $phone_numeric = \Helper::phoneToNumeric($q);
                if (!$phone_numeric) {
                    $phone_numeric = $q;
                }
                $query->where('customers.phones', 'like', '%'.$phone_numeric.'%');
            }
        });

        if ($request->exclude_email) {
            $customers_query->where('emails.email', '<>', $request->exclude_email);
        }

        if ($request->exclude_id) {
            $customers_query->where('customers.id', '<>', $request->exclude_id);
        }

        if ($limited_visibility) {
            $mailbox_ids = $user->mailboxesIdsCanView();
            
            $customers_query->join('conversations', 'conversations.customer_id', '=', 'customers.id');
            $customers_query->whereIn('conversations.mailbox_id', $mailbox_ids);
            $customers_query->groupby('customers.id');
        }

        $customers = $customers_query->paginate(20);

        foreach ($customers as $customer) {
            $id = '';
            $text = '';

            if ($request->show_fields != 'all') {
                switch ($request->show_fields) {
                    case 'email':
                        $text = $customer->email;
                        break;
                    case 'name':
                        $text = $customer->getFullName();
                        break;
                    case 'phone':
                        // Get phone which matches
                        $phones = $customer->getPhones();
                        foreach ($phones as $phone) {
                            $phone_numeric = \Helper::phoneToNumeric($q);
                            if (strstr($phone['value'], $q) || strstr($phone['n'] ?? '', $phone_numeric)) {
                                $text = $phone['value'];
                                if ($customer->getFullName()) {
                                    $text .= ' — '.$customer->getFullName();
                                }
                                $id = $phone['value'];
                                break;
                            }
                        }
                        break;
                    default:
                        $text = $customer->getNameAndEmail();
                        break;
                }
            } else {
                $text = $customer->getNameAndEmail();
            }

            if (!$id) {
                if (!empty($request->use_id)) {
                    $id = $customer->id;
                } else {
                    // https://github.com/freescout-helpdesk/freescout/issues/4057
                    $id = $customer->email ?? $customer->getMainEmail();
                }
            }
            $response['results'][] = [
                'id'   => $id,
                'text' => $text,
            ];
        }

        $response['pagination']['more'] = $customers->hasMorePages();

        return \Response::json($response);
    }

    /**
     * Search for the existing company names (used by the Company field of the customer form).
     */
    protected function ajaxSearchCompanies(Request $request)
    {
        $response = [
            'results'    => [],
            'pagination' => ['more' => false],
        ];

        $q = is_string($request->q) ? trim($request->q) : '';

        $user = auth()->user();
        $limited_visibility = config('app.limit_user_customer_visibility') && !$user->isAdmin();

        $companies_query = Customer::select('customers.company')
            ->whereNotNull('customers.company')
            ->where('customers.company', '<>', '');

        if ($q !== '') {
            $companies_query->where('customers.company', \Helper::isPgSql() ? 'ilike' : 'like', '%'.$q.'%');
        }

        if ($limited_visibility) {
            // Do not reveal companies of the customers the user can not see.
            $companies_query->join('conversations', 'conversations.customer_id', '=', 'customers.id');
            $companies_query->whereIn('conversations.mailbox_id', $user->mailboxesIdsCanView());
        }

        $companies = $companies_query
            ->groupBy('customers.company')
            ->orderBy('customers.company')
            ->paginate(20);

        foreach ($companies as $customer) {
            $response['results'][] = [
                'id'   => $customer->company,
                'text' => $customer->company,
            ];
        }

        $response['pagination']['more'] = $companies->hasMorePages();

        return \Response::json($response);
    }

    /**
     * Ajax controller.
     */
    public function ajax(Request $request)
    {
        $response = [
            'status' => 'error',
            'msg'    => '', // this is error message
        ];

        $user = auth()->user();

        switch ($request->action) {

            // Change conversation customer.
            case 'create':
                // Sanitize email the same way it is stored, otherwise the checks below
                // work with a value which differs from the stored one.
                $sanitized_email = Email::sanitizeEmail($request->email);
                if ($sanitized_email) {
                    // Truncate the same way as Customer::create() does before its lookup,
                    // so that the visibility check below works with the stored email.
                    $request->merge(['email' => Email::sanitizeLength($sanitized_email)]);
                }

                $validator_config = [
                    'first_name' => 'required|string|max:255',
                    'last_name'  => 'nullable|string|max:255',
                    'email'      => 'required|email|unique:emails,email',
                ];

                $limited_visibility = config('app.limit_user_customer_visibility') && !$user->isAdmin();
                if ($limited_visibility) {
                    $validator_config['email'] = 'required|email';
                }

                // First name or email must be specified.
                $validator = Validator::make($request->all(), $validator_config);

                if ($validator->fails()) {
                    foreach ($validator->errors()->getMessages() as $errors) {
                        foreach ($errors as $field => $message) {
                            $response['msg'] .= $message.' ';
                        }
                    }
                }

                if (!$response['msg'] && $limited_visibility) {
                    $existing_email = Email::where('email', $request->email)->first();

                    if ($existing_email
                        && $existing_email->customer
                        && !$user->can('view', $existing_email->customer)
                    ) {
                        $response['msg'] .= __('The specified email belongs to a customer from an inaccessible mailbox.');
                    }
                }

                if (!$response['msg']) {
                    $customer = Customer::create($request->email, $request->all());
                    if ($customer) {
                        session()->put('user_created_customer', $customer->id);

                        $response['email']  = $request->email;
                        $response['status'] = 'success';
                    }
                }
                break;

            // Conversations navigation
            case 'customers_pagination':
            
                $customers = app('App\Http\Controllers\ConversationsController')->searchCustomers($request, $user);

                $response['status'] = 'success';

                $response['html'] = view('customers/partials/customers_table', [
                    'customers' => $customers,
                ])->render();
                break;

            default:
                $response['msg'] = 'Unknown action';
                break;
        }

        if ($response['status'] == 'error' && empty($response['msg'])) {
            $response['msg'] = 'Unknown error occurred';
        }

        return \Response::json($response);
    }

    public function merge(Request $request, $id)
    {
        $customer = Customer::findOrFail($id);

        $this->checkLimitVisibility($customer);

        // $customers = Customer::where('id', '!=', $id)
        //     ->orderBy('first_name')
        //     ->orderBy('last_name')
        //     ->get();

        return view('customers/merge', ['customer' => $customer]);
    }

    /**
     * Merge handling function.
     */
    public function mergeSave(Request $request, $id)
    {
        $request->validate([
            'customer2_id' => 'required|exists:customers,id|not_in:'.$id,
            //'keep_attributes' => 'array'
        ], [], [
            'customer2_id' => __('Merge With'),
        ]);

        $customer = Customer::findOrFail($id);
        $customer2 = Customer::findOrFail($request->customer2_id);

        $this->checkLimitVisibility($customer);
        $this->checkLimitVisibility($customer2);

        // Ensure customers are different
        // Compare as integers: $id comes from the route as a string, and not_in is now strict.
        if ((int) $id === (int) $customer2->id) {
            return redirect()->back()->with('error', __('Cannot merge the same customer'));
        }

        // Viewing $customer2 is not enough: merging moves all of its data and deletes it.
        if (!auth()->user()->can('access_conversations', $customer2)) {
            return redirect()->back()->with('flash_error', __(':customer cannot be merged, as this customer also has conversations you do not have access to. Please ask an administrator to merge these customers.', [
                'customer' => $customer2->getFullName(true),
            ]));
        }

        $customer->mergeWith($customer2/*, $request->keep_attributes ?? []*/);

        \Session::flash('flash_success_floating', __('Customers merged successfully'));

        return redirect()->route('customers.update', ['id' => $id]);
    }
}