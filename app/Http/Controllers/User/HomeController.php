<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Jobs\DistributeBonus;
use App\Jobs\UserAllRecordDeleteJob;
use App\Models\Deposit;
use App\Models\Gateway;
use App\Models\Investment;
use App\Models\Kyc;
use App\Models\Language;
use App\Models\ManagePlan;
use App\Models\ManageTime;
use App\Models\MoneyTransfer;
use App\Models\Ranking;
use App\Models\SupportTicket;
use App\Models\Transaction;
use App\Models\User;
use App\Rules\PhoneLength;
use App\Traits\Notify;
use App\Traits\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Hash;
use Facades\App\Services\BasicService;


class HomeController extends Controller
{
    use Upload, Notify;

    public function __construct()
    {
        $this->middleware(['auth']);
        $this->middleware(function ($request, $next) {
            $this->user = auth()->user();
            return $next($request);
        });
    }

    public function saveToken(Request $request)
    {
        try {
            Auth::user()
                ->fireBaseToken()
                ->create([
                    'token' => $request->token,
                ]);
            return response()->json([
                'msg' => 'token saved successfully.',
            ]);
        } catch (\Exception $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }


    public function index()
    {


        $data['totalTeamInvest'] = teamInvest(Auth::user());

        $user = Auth::user();
        $data['user'] = $user;
        $data['firebaseNotify'] = config('firebase');
        $data['walletBalance'] = $user->balance+0;
        $data['interestBalance'] = $user->interest_balance+0;
        $data['totalDeposit'] = $user->total_deposit+0;
        $data['lastPayout'] = getAmount(optional($this->user->payout()->whereStatus(2)->latest()->first())->amount_in_base_currency);
        $data['totalPayout'] = getAmount($this->user->payout()->whereStatus(2)->sum('amount_in_base_currency'));
        $data['depositBonus'] = getAmount($this->user->referralBonusLog()->where('type', 'deposit')->sum('amount'));
        $data['investBonus'] = getAmount($this->user->referralBonusLog()->where('type', 'invest')->sum('amount'));
        $data['totalBonus'] = getAmount($this->user->referralBonusLog()->sum('amount'));
        $data['lastBonus'] = getAmount(optional($this->user->referralBonusLog()->latest()->first())->amount);

        $data['totalInterestProfit'] = getAmount($this->user->transaction()->where('balance_type', 'interest_balance')->where('trx_type', '+')->sum('amount') + 0, 2);

        $roi = Investment::where('user_id', $user->id)
            ->selectRaw('SUM( amount ) AS totalInvestAmount')
            ->selectRaw('COUNT( id ) AS totalInvest')
            ->selectRaw('COUNT(CASE WHEN status = 0  THEN id END) AS completed')
            ->selectRaw('COUNT(CASE WHEN status = 1  THEN id END) AS running')
            ->selectRaw('SUM(CASE WHEN maturity != -1  THEN maturity * profit END) AS expectedProfit')
            ->selectRaw('SUM(recurring_time * profit) AS returnProfit')
            ->get()->makeHidden('nextPayment')->toArray();
        $data['roi'] = collect($roi)->collapse();
        $data['ticket'] = SupportTicket::where('user_id', Auth::id())->count();

        $monthlyInvestment = collect(['January' => 0, 'February' => 0, 'March' => 0, 'April' => 0, 'May' => 0, 'June' => 0, 'July' => 0, 'August' => 0, 'September' => 0, 'October' => 0, 'November' => 0, 'December' => 0]);
        Investment::where('user_id', $this->user->id)
            ->whereBetween('created_at', [
                Carbon::now()->startOfYear(),
                Carbon::now()->endOfYear(),
            ])
            ->select(
                DB::raw('sum(amount) as totalAmount'),
                DB::raw("DATE_FORMAT(created_at,'%M') as months")
            )
            ->groupBy(DB::raw("MONTH(created_at)"))
            ->get()->makeHidden('nextPayment')->map(function ($item) use ($monthlyInvestment) {
                $monthlyInvestment->put($item['months'], round($item['totalAmount'], 2));
            });
        $monthly['investment'] = $monthlyInvestment;


        $monthlyPayout = collect(['January' => 0, 'February' => 0, 'March' => 0, 'April' => 0, 'May' => 0, 'June' => 0, 'July' => 0, 'August' => 0, 'September' => 0, 'October' => 0, 'November' => 0, 'December' => 0]);
        $this->user->payout()->whereStatus(2)
            ->whereBetween('created_at', [
                Carbon::now()->startOfYear(),
                Carbon::now()->endOfYear(),
            ])
            ->select(
                DB::raw('sum(amount_in_base_currency) as totalAmount'),
                DB::raw("DATE_FORMAT(created_at,'%M') as months")
            )
            ->groupBy(DB::raw("MONTH(created_at)"))
            ->get()->map(function ($item) use ($monthlyPayout) {
                $monthlyPayout->put($item['months'], round($item['totalAmount'], 2));
            });
        $monthly['payout'] = $monthlyPayout;


        $monthlyFunding = collect(['January' => 0, 'February' => 0, 'March' => 0, 'April' => 0, 'May' => 0, 'June' => 0, 'July' => 0, 'August' => 0, 'September' => 0, 'October' => 0, 'November' => 0, 'December' => 0]);
        $this->user->deposits()
            ->where('depositable_type', 'App\Models\Deposit')
            ->whereStatus(1)
            ->whereBetween('created_at', [
                Carbon::now()->startOfYear(),
                Carbon::now()->endOfYear(),
            ])
            ->select(
                DB::raw('sum(payable_amount_in_base_currency) as totalAmount'),
                DB::raw("DATE_FORMAT(created_at,'%M') as months")
            )
            ->groupBy(DB::raw("MONTH(created_at)"))
            ->get()->map(function ($item) use ($monthlyFunding) {
                $monthlyFunding->put($item['months'], round($item['totalAmount'], 2));
            });
        $monthly['funding'] = $monthlyFunding;


        $monthlyReferralInvestBonus = collect(['January' => 0, 'February' => 0, 'March' => 0, 'April' => 0, 'May' => 0, 'June' => 0, 'July' => 0, 'August' => 0, 'September' => 0, 'October' => 0, 'November' => 0, 'December' => 0]);
        $this->user->referralBonusLog()->where('type', 'invest')
            ->whereBetween('created_at', [
                Carbon::now()->startOfYear(),
                Carbon::now()->endOfYear(),
            ])
            ->select(
                DB::raw('sum(amount) as totalAmount'),
                DB::raw("DATE_FORMAT(created_at,'%M') as months")
            )
            ->groupBy(DB::raw("MONTH(created_at)"))
            ->get()->map(function ($item) use ($monthlyReferralInvestBonus) {
                $monthlyReferralInvestBonus->put($item['months'], round($item['totalAmount'], 2));
            });

        $monthly['referralInvestBonus'] = $monthlyReferralInvestBonus;


        $monthlyReferralFundBonus = collect(['January' => 0, 'February' => 0, 'March' => 0, 'April' => 0, 'May' => 0, 'June' => 0, 'July' => 0, 'August' => 0, 'September' => 0, 'October' => 0, 'November' => 0, 'December' => 0]);

        $this->user->referralBonusLog()->where('type', 'deposit')
            ->whereBetween('created_at', [
                Carbon::now()->startOfYear(),
                Carbon::now()->endOfYear(),
            ])
            ->select(
                DB::raw('sum(amount) as totalAmount'),
                DB::raw("DATE_FORMAT(created_at,'%M') as months")
            )
            ->groupBy(DB::raw("MONTH(created_at)"))
            ->get()->map(function ($item) use ($monthlyReferralFundBonus) {
                $monthlyReferralFundBonus->put($item['months'], round($item['totalAmount'], 2));
            });
        $monthly['referralFundBonus'] = $monthlyReferralFundBonus;

        $latestRegisteredUser = User::where('referral_id', $this->user->id)->latest()->first();
        return view(template() . 'user.dashboard', $data, compact('monthly', 'latestRegisteredUser'));
    }


    public function profile()
    {
        $data['user'] = Auth::user();
        $data['languages'] = Language::all();
        $data['kyc'] = Kyc::where('status', 1)->get();
        return view(template() . 'user.profile.my_profile', $data);
    }

    public function profileUpdateImage(Request $request)
    {
        try {
            $request->validate([
                'image' => 'required|image|mimes:png,jpg|max:3072',
            ]);
            $user = Auth::user();
            if ($request->hasFile('image')) {
                $image = $this->fileUpload($request->image, config('filelocation.userProfile.path'), null, null, 'avif', 60, $user->image, $user->image_driver);
                if ($image) {
                    $profileImage = $image['path'];
                    $ImageDriver = $image['driver'];
                }
            }
            $user->image = $profileImage ?? $user->image;
            $user->image_driver = $ImageDriver ?? $user->image_driver;
            $user->save();
            return response()->json('Updated Successfully.');
        } catch (\Exception $exception) {
            return response()->json(['err' => $exception->getMessage()], 200);
        }
    }

    public function profileUpdate(Request $request)
    {
        $languages = Language::all()->map(function ($item) {
            return $item->id;
        });

        $req = $request->except('_method', '_token');
        $user = Auth::user();
        $phoneCode = $request->phone_code;
        $rules = [
            'first_name' => 'required|string|min:1',
            'last_name' => 'required|string|min:1',
            'email' => 'required|email:rfc,dns|unique:users,email,' . $user->id,
            'phone' => ['required', 'string', new PhoneLength($phoneCode), Rule::unique('users', 'phone')->ignore($user->id)],
            'phone_code' => 'required | max:15',
            'country_code' => 'required | string | max:80',
            'country' => 'required | string | max:80',
            'username' => "sometimes|required|alpha_dash|min:5|unique:users,username," . $user->id,
            'address' => 'required',
            'language' => Rule::in($languages),
        ];
        $message = [
            'firstname.required' => 'First Name field is required',
            'lastname.required' => 'Last Name field is required',
        ];

        $validator = Validator::make($req, $rules, $message);
        if ($validator->fails()) {
            $validator->errors()->add('profile', '1');
            return back()->withErrors($validator)->withInput();
        }
        try {
            $user->language_id = $req['language'] ?? null;
            $user->firstname = $req['first_name'];
            $user->lastname = $req['last_name'];
            $user->email = $req['email'];
            $user->username = $req['username'];
            $user->address = $req['address'];
            $user->phone = $req['phone'];
            $user->phone_code = $req['phone_code'];
            $user->country_code = $req['country_code'];
            $user->country = $req['country'];
            $user->save();
            return back()->with('success', 'Updated Successfully.');
        } catch (\Exception $exception) {
            Log::error('Profile update failed.', ['exception' => $exception::class]);
            return back()->with('error', 'We could not save your profile changes. Please try again later.');
        }
    }


    public function updatePassword(Request $request)
    {
        $rules = [
            'current_password' => "required",
            'password' => "required|min:5|confirmed",
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return back()->withErrors($validator)->withInput();
        }
        $user = Auth::user();
        try {
            if (Hash::check($request->current_password, $user->password)) {
                $user->password = bcrypt($request->password);
                $user->save();
                return back()->with('success', 'Password Changes successfully.');
            } else {
                throw new \Exception('Current password did not match');
            }
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }


    public function addFund()
    {
        $data['basic'] = basicControl();
        $data['gateways'] = Gateway::where('status', 1)->orderBy('sort_by', 'ASC')->get();
        return view(template() . 'user.fund.add_fund', $data);
    }

    public function fund(Request $request)
    {
        $trx_id = null;
        if (isset($request->trx_id) && $request->trx_id) {
            $trx_id = $request->trx_id;
        }
        $status = null;
        if (isset($request->status)) {
            $status = $request->status;
        }
        $dateSearch = null;
        if (isset($request->date_time) && $request->date_time) {
            $dateSearch = $request->date_time;
            $date = preg_match("/^[0-9]{2,4}\-[0-9]{1,2}\-[0-9]{1,2}$/", $dateSearch);
        }
        $userId = Auth::id();
        $funds = Deposit::with(['depositable', 'gateway'])
            ->where('user_id', $userId)
            ->when(isset($trx_id) && $trx_id, function ($q) use ($trx_id) {
                return $q->where('trx_id', $trx_id);
            })
            ->when(isset($status) && $status !== 0 && $status !== 'all', function ($q) use ($status) {
                return $q->where('status', $status);
            })
            ->when(isset($dateSearch) && $dateSearch, function ($q) use ($dateSearch) {
                return $q->whereDate('created_at', $dateSearch);
            })
            ->orderBy('id', 'desc')
            ->latest()->paginate(12);

        return view(template() . 'user.fund.index', compact('funds'));
    }

    public function planList()
    {
        $plans = ManagePlan::where('status', 1)->paginate(10);
        return view(template() . 'user.plan.index', compact('plans'));
    }

    public function investHistory()
    {

        $investments = Investment::query()
            ->with('plan')
            ->where('user_id', Auth::id())
            ->paginate(10);

        return view(template() . 'user.invest_history.index', compact('investments'));
    }

    public function moneyTransfer()
    {
        $page_title = "Balance Transfer";
        return view(template() . 'user.money_transfer.index', compact('page_title'));
    }

    public function moneyTransferConfirm(Request $request)
    {
        $this->validate($request, [
            'email' => 'required|email',
            'amount' => 'required|numeric|gt:0',
            'wallet_type' => ['required', Rule::in(['balance', 'interest_balance'])],
            'password' => 'required'
        ], [
            'wallet_type.required' => 'Please Select a wallet'
        ]);

        $basic = basicControl();
        $email = trim($request->email);

        $receiver = User::where('email', $email)->first();


        if (!$receiver) {
            session()->flash('error', 'This Email  could not Found!');
            return back();
        }
        if ($receiver->id == Auth::id()) {
            session()->flash('error', 'This Email  could not Found!');
            return back()->withInput();
        }

        if ($receiver->status == 0) {
            session()->flash('error', 'Invalid User!');
            return back()->withInput();
        }


        if ($request->amount < $basic->min_transfer) {
            session()->flash('error', 'Minimum Transfer Amount ' . $basic->min_transfer . ' ' . basicControl()->currency_symbol);
            return back()->withInput();
        }
        if ($request->amount > $basic->max_transfer) {
            session()->flash('error', 'Maximum Transfer Amount ' . $basic->max_transfer . ' ' . $basic->currency);
            return back()->withInput();
        }

        $transferAmount = round((float) $request->amount, 2);
        $transferCharge = ($transferAmount * $basic->transfer_charge) / 100;
        $user = Auth::user();
        $wallet_type = $request->wallet_type;
        if (!Hash::check($request->password, $user->password)) {
            return back()->withInput()->with('error', 'Password does not match.');
        }

        try {
            [$sender, $recipient, $sendTaka] = DB::transaction(function () use ($user, $receiver, $wallet_type, $transferAmount, $transferCharge) {
                $lockedUsers = User::whereIn('id', [$user->id, $receiver->id])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $sender = $lockedUsers->get($user->id);
                $recipient = $lockedUsers->get($receiver->id);

                if (!$sender || !$recipient || (int) $recipient->status === 0) {
                    throw new \DomainException('The recipient account is unavailable.');
                }

                if ((float) $sender->{$wallet_type} < $transferAmount + $transferCharge) {
                    throw new \DomainException('Insufficient balance.');
                }

                $recentTransfer = MoneyTransfer::where('sender_id', $sender->id)
                    ->where('receiver_id', $recipient->id)
                    ->latest()
                    ->first();

                if ($recentTransfer && Carbon::parse($recentTransfer->send_at)->isFuture()) {
                    $seconds = Carbon::now()->diffInSeconds(Carbon::parse($recentTransfer->send_at));
                    throw new \DomainException('Please wait ' . gmdate('i:s', $seconds) . ' before sending another transfer to this user.');
                }

                $sender->{$wallet_type} = round((float) $sender->{$wallet_type} - ($transferCharge + $transferAmount), 2);
                $recipient->{$wallet_type} = round((float) $recipient->{$wallet_type} + $transferAmount, 2);
                $sender->save();
                $recipient->save();

                $transfer = new MoneyTransfer();
                $transfer->sender_id = $sender->id;
                $transfer->receiver_id = $recipient->id;
                $transfer->amount = $transferAmount;
                $transfer->charge = $transferCharge;
                $transfer->send_at = Carbon::now()->addMinute();
                $transfer->save();

                $transaction = new Transaction();
                $transaction->user_id = $sender->id;
                $transaction->amount = $transferAmount;
                $transaction->charge = $transferCharge;
                $transaction->trx_type = '-';
                $transaction->balance_type = $wallet_type;
                $transaction->remarks = 'Balance Transfer to ' . $recipient->email;
                $transaction->trx_id = $transfer->trx;
                $transaction->final_balance = $sender->{$wallet_type};
                $transaction->save();

                return [$sender, $recipient, $transfer];
            }, 3);
        } catch (\DomainException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('Balance transfer could not be completed.', ['exception' => $exception::class]);
            return back()->withInput()->with('error', 'We could not confirm this transfer. Check your transaction history before trying again.');
        }

        try {
            $currentDate = dateTime(Carbon::now());
            $msg = [
                'send_user' => $sender->fullname,
                'to_user' => $recipient->fullname,
                'amount' => currencyPosition($transferAmount),
            ];
            $actionAdmin = [
                'name' => $sender->firstname . ' ' . $sender->lastname,
                'image' => getFile($sender->image_driver, $sender->image),
                'link' => route('admin.transaction'),
                'icon' => 'fas fa-ticket-alt text-white',
            ];
            $userAction = [
                'link' => route('user.dashboard'),
                'icon' => 'fa fa-money-bill-alt text-white',
            ];

            $this->userPushNotification($sender, 'SENDER_NOTIFY_BALANCE_TRANSFER', $msg, $userAction);
            $this->userFirebasePushNotification($sender, 'SENDER_NOTIFY_BALANCE_TRANSFER', $msg, route('user.dashboard'));
            $this->sendMailSms($sender, 'SENDER_NOTIFY_BALANCE_TRANSFER', $msg);
            $this->userPushNotification($recipient, 'RECEIVER_NOTIFY_BALANCE_TRANSFER', $msg, $userAction);
            $this->userFirebasePushNotification($recipient, 'RECEIVER_NOTIFY_BALANCE_TRANSFER', $msg, route('user.dashboard'));
            $this->sendMailSms($recipient, 'RECEIVER_NOTIFY_BALANCE_TRANSFER', $msg);
            $this->adminPushNotification('ADMIN_NOTIFY_BALANCE_TRANSFER', $msg, $actionAdmin);
            $this->adminFirebasePushNotification('ADMIN_NOTIFY_BALANCE_TRANSFER', $msg, route('admin.transaction'));
            $this->adminMail('ADMIN_NOTIFY_BALANCE_TRANSFER', [
                'send_user' => $sender->fullname,
                'to_user' => $recipient->fullname,
                'amount' => currencyPosition($transferAmount),
                'date' => $currentDate,
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Balance transfer notifications could not be sent.', ['exception' => $exception::class]);
        }

        return redirect()->route('user.money-transfer')->with('success', 'Balance transfer completed successfully.');
    }

    public function transaction(Request $request)
    {
        $trx_id = null;
        if (isset($request->transaction_id) && $request->transaction_id) {
            $trx_id = $request->transaction_id;
        }
        $remark = null;
        if (isset($request->remark)) {
            $remark = $request->remark;
        }
        $dateSearch = null;
        if (isset($request->date) && $request->date) {
            $dateSearch = $request->date;
        }

        $user = Auth::user();

        $transactions = $user->transaction()
            ->when($dateSearch, function ($query) use ($dateSearch) {
                $query->whereDate('created_at', $dateSearch);
            })
            ->when($remark, function ($query) use ($remark) {
                $query->where('remarks', 'LIKE', '%' . $remark . '%');
            })
            ->when($trx_id, function ($query) use ($trx_id) {

                $query->where('trx_id', $trx_id);
            })
            ->orderBy('id', 'DESC')->paginate(12);
        return view(template() . 'user.transaction.index', compact('transactions'));
    }

    public function referral()
    {
        $userId = Auth::id();
        $data['title'] = "My Referrals";
        $data['directReferralUsers'] = getDirectReferralUsers($userId);
        return view(template() . 'user.referral.index', $data);
    }

    public function terminate($id)
    {
        if (!basicControl()->user_termination) {
            abort(403);
        }
        $investment = Investment::where('id', $id)->where('user_id', Auth::id())->first();
        if (!$investment) {
            abort(404);
        }
        try {
            [$investment, $user] = DB::transaction(function () use ($investment) {
                $lockedInvestment = Investment::whereKey($investment->id)->lockForUpdate()->firstOrFail();
                if ((int) $lockedInvestment->status !== 1) {
                    throw new \DomainException('This investment is no longer active.');
                }

                $user = User::whereKey($lockedInvestment->user_id)->lockForUpdate()->firstOrFail();
                $charge = ((float) $lockedInvestment->amount * (float) basicControl()->terminate_charge) / 100;
                if ((float) $user->balance < $charge) {
                    throw new \DomainException('Insufficient balance to pay the termination charge.');
                }

                $user->balance = (float) $user->balance - $charge + (float) $lockedInvestment->amount;
                $user->save();
                $lockedInvestment->status = 2;
                $lockedInvestment->save();

                return [$lockedInvestment->fresh('plan'), $user->fresh()];
            }, 3);
        } catch (\DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('Investment termination could not be completed.', [
                'investment_id' => $investment->id,
                'exception' => $exception::class,
            ]);
            return back()->with('error', 'We could not confirm this change. Check your investment history before trying again.');
        }
        $msg = [
            'plan_name' => optional($investment->plan)->name,
            'amount' => $investment->amount,
        ];
        $action = [
            "link" => route('user.invest-history'),
            "icon" => "fa fa-money-bill-alt text-white"
        ];
        try {
            $this->userPushNotification($user, 'TERMINATE_INVESTMENT', $msg, $action);
            $this->userFirebasePushNotification($user, 'TERMINATE_INVESTMENT', $msg, route('user.invest-history'));
            $this->sendMailSms($user, 'TERMINATE_INVESTMENT', $msg);
        } catch (\Throwable $exception) {
            Log::warning('Investment termination notification failed.', ['exception' => $exception::class]);
        }
        return back()->with('success', 'Investment has been Terminated');
    }

    public function getReferralUser(Request $request)
    {
        $data = getDirectReferralUsers($request->userId);
        $directReferralUsers = $data->map(function ($user) {
            return [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'phone' => $user->phone,
                'count_direct_referral' => count(getDirectReferralUsers($user->id)),
                'joined_at' => dateTime($user->created_at),
            ];
        });

        return response()->json(['data' => $directReferralUsers]);
    }

    public function referralBonus(Request $request)
    {
        $search = $request->all();
        $dateSearch = null;
        if (isset($request->date) && $request->date) {
            $dateSearch = $request->date;
        }

        $title = "Referral Bonus";
        $user = Auth::user();
        $transactions = $user->referralBonusLog()->latest()
            ->with('bonusBy:id,firstname,lastname')
            ->when(isset($search['name']), function ($query) use ($search) {
                return $query->whereHas('bonusBy', function ($query) use ($search) {
                    $query->where('firstname', 'LIKE', '%' . $search['name'] . '%')
                        ->orWhere('lastname', 'LIKE', '%' . $search['name'] . '%')
                        ->orWhere(DB::raw("CONCAT(firstname, ' ', lastname)"), 'LIKE', '%' . $search['name'] . '%');
                });
            })
            ->when($dateSearch, function ($query) use ($dateSearch) {
                $query->whereDate('created_at', $dateSearch);
            })
            ->paginate(12);
        return view(template() . 'user.referral.bonus', compact('title', 'transactions'));
    }

    public function badges()
    {
        $data['allBadges'] = Ranking::orderBy('sort_by', 'ASC')->get();
        return view(template() . 'user.badge.index', $data);
    }

    public function purchasePlan(Request $request)
    {
        $this->validate($request, [
            'balance_type' => 'required|in:balance,interest_balance,checkout',
            'amount' => 'required|numeric|gt:0',
            'plan_id' => 'required',
        ]);

        $user = Auth::user();
        $plan = ManagePlan::where('id', $request->plan_id)->where('status', 1)->first();
        if (!$plan) {
            return back()->with('error', 'Invalid Plan Request');
        }
        $timeManage = ManageTime::where('time', $plan->schedule)->first();
        if (!$timeManage) {
            return back()->with('error', 'This investment plan is temporarily unavailable. Please try again later.');
        }

        $balance_type = $request->balance_type;
        $amount = $request->amount;
        $basic = basicControl();
        if ($plan->fixed_amount == '0' && $amount < $plan->minimum_amount) {
            return back()->with('error', "Invest Limit " . $plan->price);
        } elseif ($plan->fixed_amount == '0' && $amount > $plan->maximum_amount) {
            return back()->with('error', "Invest Limit " . $plan->price);
        } elseif ($plan->fixed_amount != '0' && $amount != $plan->fixed_amount) {
            return back()->with('error', "Please invest " . $plan->price);
        }

        if ($balance_type == "checkout") {
            session()->put('amount', encrypt($amount));
            session()->put('plan_id', encrypt($plan->id));
            return redirect()->route('user.payment');
        }

        $throttleKey = 'purchase-plan:' . $user->id;
        // Check if the user has hit the throttle limit
        if (RateLimiter::tooManyAttempts($throttleKey, 1)) {  // Adjust '5' to desired max attempts
            return back()->with('error', 'Too many requests. Please wait 60 seconds before trying again.');
        }
        RateLimiter::hit($throttleKey, 59);



        try {
            [$user, $invest] = DB::transaction(function () use ($user, $plan, $timeManage, $balance_type, $amount) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                if ((float) $lockedUser->{$balance_type} < $amount) {
                    throw new \DomainException('Insufficient balance.');
                }

                $profit = ($plan->profit_type == 1) ? ($amount * $plan->profit) / 100 : $plan->profit;
                $maturity = ($plan->is_lifetime == 1) ? '-1' : $plan->repeatable;
                $invest = BasicService::makeInvest($lockedUser, $plan, $amount, $profit, $maturity, $timeManage);
                if (!$invest) {
                    throw new \RuntimeException('The investment could not be created.');
                }

                $lockedUser->{$balance_type} = getAmount($lockedUser->{$balance_type} - $amount);
                $lockedUser->total_invest += $amount;
                $lockedUser->save();

                $transaction = BasicService::makeTransaction($lockedUser, $amount, 0, '-', $balance_type, $invest->trx, 'Invested On ' . $plan->name);
                $invest->transactional()->save($transaction);

                return [$lockedUser->fresh(), $invest];
            }, 3);
        } catch (\DomainException $exception) {
            return back()->with('error', $exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('Investment purchase could not be completed.', [
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'exception' => $exception::class,
            ]);
            return back()->with('error', 'We could not confirm this investment. Check your investment history before trying again.');
        }

        try {
            if ($basic->investment_commission == 1) {
                DistributeBonus::dispatch($user, $amount, 'invest');
            }

            $msg = [
                'username' => $user->username,
                'amount' => currencyPosition($amount),
                'currency' => $basic->currency_symbol,
                'plan_name' => $plan->name,
            ];
            $actionAdmin = [
                'name' => $user->firstname . ' ' . $user->lastname,
                'image' => getFile($user->image_driver, $user->image),
                'link' => '#',
                'icon' => 'fas fa-ticket-alt text-white',
            ];
            $userAction = ['link' => route('user.invest-history'), 'icon' => 'fa fa-money-bill-alt'];
            $this->adminMail('PLAN_PURCHASE_NOTIFY_TO_ADMIN', $msg);
            $this->adminPushNotification('PLAN_PURCHASE_NOTIFY_TO_ADMIN', $msg, $actionAdmin);
            $this->adminFirebasePushNotification('PLAN_PURCHASE_NOTIFY_TO_ADMIN', $msg, '#');
            $this->userPushNotification($user, 'PLAN_PURCHASE_NOTIFY_TO_USER', $msg, $userAction);
            $this->userFirebasePushNotification($user, 'PLAN_PURCHASE_NOTIFY_TO_USER', $msg, route('user.invest-history'));
            $this->sendMailSms($user, 'PLAN_PURCHASE_NOTIFY_TO_USER', $msg);
        } catch (\Throwable $exception) {
            Log::warning('Investment purchase notifications failed.', ['exception' => $exception::class]);
        }

        return back()->with('success', 'Plan has been Purchased Successfully');
    }


    public function payment()
    {
        $encPlanId = session()->get('plan_id');
        if ($encPlanId == null) {
            return redirect(route('user.addFund'));
        }
        $plan = ManagePlan::where('id', decrypt($encPlanId))->where('status', 1)->firstOrFail();
        $amount = session()->get('amount');
        $data['totalPayment'] = decrypt($amount);
        $data['gateways'] = Gateway::where('status', 1)->orderBy('sort_by', 'ASC')->get();
        $data['plan'] = $plan;
        return view(template() . 'user.plan.payment', $data);
    }


}
