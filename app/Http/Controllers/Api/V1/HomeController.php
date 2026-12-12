<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Deposit;
use App\Traits\ApiValidation;
use App\Traits\Notify;
use App\Jobs\DistributeBonus;
use App\Models\ContentDetails;
use App\Models\Fund;
use App\Models\Gateway;
use App\Models\Investment;
use App\Models\Language;
use App\Models\ManagePlan;
use App\Models\ManageTime;
use App\Models\MoneyTransfer;
use App\Models\Payout;
use App\Models\Ranking;
use App\Models\SupportTicket;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Facades\App\Services\BasicService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class HomeController extends Controller
{
    use ApiValidation, Notify;

    public function planList()
    {

        $data['balance'] = 'Deposit Balance - ' .currencyPosition(getAmount(auth()->user()->balance));
        $data['interest_balance'] = 'Interest Balance - ' . currencyPosition(getAmount(auth()->user()->interest_balance));

        $planArr = [];
        $data['plans'] = ManagePlan::where('status', 1)->get()->map(function ($query) use ($planArr) {
            $planArr['id'] = $query->id;
            $planArr['name'] = $query->name;
            $planArr['min'] = $query->minimum_amount??0;
            $planArr['max'] = $query->maximum_amount??0;
            $planArr['price'] = $query->price;
            $planArr['profit'] = getAmount($query->profit);
            $planArr['profitType'] = ($query->profit_type == 1) ? '%' : config('basic.currency_symbol');
            $planArr['profitFor'] = ($query->is_lifetime == 1) ? 'Lifetime' : 'Every ' . $query->profitFor();
            $planArr['capitalBack'] = ($query->is_capital_back == 1) ? 'Yes' : 'No';
            $planArr['capitalEarning'] = $query->capitalCal();
            return $planArr;
        });
        return response()->json($this->withSuccess($data));
    }

    public function investHistory()
    {

        $basic = basicControl();
        try {
            $array = [];
            $investments = tap(auth()->user()->invests()
                ->paginate($basic->paginate), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['planName'] = optional($query->plan)->name ?? null;
                    $array['amount'] = $query->amount ?? null;
                    $array['currency'] = $basic->base_currency ?? null;
                    $array['returnInvest'] = getAmount($query->profit) . ' ' . $basic->base_currency . ' ' . (($query->period == '-1') ? trans('For Lifetime') : 'per ' . trans($query->point_in_text));
                    $array['receivedAmount'] = $query->recurring_time . 'x' . $query->profit . ' = ' . getAmount($query->recurring_time * $query->profit) . ' ' . $basic->base_currency;
                    $array['percentPayment'] = ($query->status == 1) ? $query->nextPayment : null;
                    $array['nextPaymentDate'] = ($query->status == 1) ? $query->afterward : null;
                    return $array;
                });
            });

            if ($investments) {
                return response()->json($this->withSuccess($investments));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function fundHistory()
    {
        $basic = basicControl();
        try {
            $array = [];
            $funds = tap(Deposit::query()->where('user_id', auth()->id())->where('status', '!=', 0)
                ->orderBy('id', 'DESC')->with('gateway')
                ->paginate($basic->paginate), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['transactionId'] = $query->trx_id ?? null;
                    $array['gateway'] = optional($query->gateway)->name ?? null;
                    $array['currency'] = $basic->base_currency ?? null;
                    $array['amount'] = getAmount($query->amount) . ' ' . $basic->base_currency;
                    $array['charge'] = getAmount($query->charge) . ' ' . $basic->base_currency;
                    $array['status'] = ($query->status == 1) ? 'Complete' : (($query->status == 2) ? 'Pending' : 'Cancel');
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A');
                    return $array;
                });
            });

            if ($funds) {
                return response()->json($this->withSuccess($funds));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function fundHistorySearch(Request $request)
    {
        $basic = basicControl();
        $search = $request->all();
        $dateSearch = $request->date_time;
        $date = preg_match("/^[0-9]{2,4}\-[0-9]{1,2}\-[0-9]{1,2}$/", $dateSearch);

        try {
            $array = [];
            $funds = tap(Deposit::query()->orderBy('id', 'DESC')
                ->where('user_id', auth()->id())->where('status', '!=', 0)
                ->when(isset($search['name']), function ($query) use ($search) {
                    return $query->where('trx_id', $search['name']);
                })
                ->when($date == 1, function ($query) use ($dateSearch) {
                    return $query->whereDate("created_at", $dateSearch);
                })
                ->when(isset($search['status']), function ($query) use ($search) {
                    return $query->where('status', $search['status']);
                })
                ->with('gateway')
                ->paginate($basic->paginate), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['transactionId'] = $query->trx_id ?? null;
                    $array['gateway'] = optional($query->gateway)->name ?? null;
                    $array['currency'] = $basic->base_currency ?? null;
                    $array['amount'] = getAmount($query->amount) . ' ' . $basic->base_currency;
                    $array['charge'] = getAmount($query->charge) . ' ' . $basic->base_currency;
                    $array['status'] = ($query->status == 1) ? 'Complete' : (($query->status == 2) ? 'Pending' : 'Cancel');
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A');
                    return $array;
                });
            });

            if ($funds) {
                return response()->json($this->withSuccess($funds));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function moneyTransferPost(Request $request)
    {
        $validateUser = Validator::make($request->all(),
            [
                'email' => 'required|email',
                'amount' => 'required|numeric|gt:0',
                'wallet_type' => ['required', Rule::in(['balance', 'interest_balance'])],
                'password' => 'required'
            ]);

        if ($validateUser->fails()) {
            return response()->json($this->withErrors(collect($validateUser->errors())->collapse()[0]));
        }

        $basic = basicControl();
        $email = trim($request->email);

        $receiver = User::where('email', $email)->first();


        if (!$receiver) {
            return response()->json($this->withErrors('This Email  could not Found!'));
        }
        if ($receiver->id == Auth::id()) {
            return response()->json($this->withErrors('This Email  could not Found!'));
        }

        if ($receiver->status == 0) {
            return response()->json($this->withErrors('Invalid User!'));
        }


        if ($request->amount < $basic->min_transfer) {
            return response()->json($this->withErrors('Minimum Transfer Amount ' . $basic->min_transfer . ' ' . $basic->currency));
        }
        if ($request->amount > $basic->max_transfer) {
            return response()->json($this->withErrors('Maximum Transfer Amount ' . $basic->max_transfer . ' ' . $basic->currency));
        }

        $user = Auth::user();
        if (!Hash::check($request->password, $user->password)) {
            return response()->json($this->withErrors('Password does not match.'));
        }

        $amount = round((float) $request->amount, 2);
        $transferCharge = ($amount * $basic->transfer_charge) / 100;
        $walletType = $request->wallet_type;

        try {
            [$user, $receiver] = DB::transaction(function () use ($user, $receiver, $walletType, $amount, $transferCharge) {
                $lockedUsers = User::whereIn('id', [$user->id, $receiver->id])
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $sender = $lockedUsers->get($user->id);
                $recipient = $lockedUsers->get($receiver->id);
                if (!$sender || !$recipient || (int) $recipient->status === 0) {
                    throw new \DomainException('The recipient account is unavailable.');
                }
                if ((float) $sender->{$walletType} < $amount + $transferCharge) {
                    throw new \DomainException('Insufficient balance.');
                }

                $recentTransfer = MoneyTransfer::where('sender_id', $sender->id)
                    ->where('receiver_id', $recipient->id)->latest()->first();
                if ($recentTransfer && Carbon::parse($recentTransfer->send_at)->isFuture()) {
                    $seconds = Carbon::now()->diffInSeconds(Carbon::parse($recentTransfer->send_at));
                    throw new \DomainException('Please wait ' . gmdate('i:s', $seconds) . ' before sending another transfer to this user.');
                }

                $sender->{$walletType} = round((float) $sender->{$walletType} - ($transferCharge + $amount), 2);
                $recipient->{$walletType} = round((float) $recipient->{$walletType} + $amount, 2);
                $sender->save();
                $recipient->save();

                $transfer = new MoneyTransfer();
                $transfer->sender_id = $sender->id;
                $transfer->receiver_id = $recipient->id;
                $transfer->amount = $amount;
                $transfer->charge = $transferCharge;
                $transfer->send_at = Carbon::now()->addMinute();
                $transfer->save();

                $transaction = new Transaction();
                $transaction->user_id = $sender->id;
                $transaction->amount = $amount;
                $transaction->charge = $transferCharge;
                $transaction->trx_type = '-';
                $transaction->balance_type = $walletType;
                $transaction->remarks = 'Balance Transfer to ' . $recipient->email;
                $transaction->trx_id = $transfer->trx;
                $transaction->final_balance = $sender->{$walletType};
                $transaction->save();

                return [$sender->fresh(), $recipient->fresh()];
            }, 3);
        } catch (\DomainException $exception) {
            return response()->json($this->withErrors($exception->getMessage()));
        } catch (\Throwable $exception) {
            Log::error('API balance transfer could not be completed.', ['exception' => $exception::class]);
            return response()->json($this->withErrors('We could not confirm this transfer. Check your transaction history before trying again.'), 500);
        }

        try {
            $this->moneyTransNotify($user, $receiver, $amount, $basic);
        } catch (\Throwable $exception) {
            Log::warning('API balance transfer notifications failed.', ['exception' => $exception::class]);
        }

        return response()->json($this->withSuccess('Balance transfer completed successfully.'));
    }

    public function moneyTransNotify($user, $receiver, $amount, $basic)
    {
        $currentDate = dateTime(\Illuminate\Support\Carbon::now());
        $msg = [
            'send_user' => $user->fullname,
            'to_user' => $receiver->fullname,
            'amount' => currencyPosition($amount),
        ];
        $actionAdmin = [
            "name" => $user->firstname . ' ' . $user->lastname,
            "image" => getFile($user->image_driver, $user->image),
            "link" => route('admin.transaction'),
            "icon" => "fas fa-ticket-alt text-white"
        ];

        $userAction = [
            "link" => route('user.dashboard'),
            "icon" => "fa fa-money-bill-alt text-white"
        ];

        //sender
        $this->userPushNotification($user, 'SENDER_NOTIFY_BALANCE_TRANSFER', $msg, $userAction);
        $this->userFirebasePushNotification($user, 'SENDER_NOTIFY_BALANCE_TRANSFER', $msg, route('user.dashboard'));
        $this->sendMailSms($user,'SENDER_NOTIFY_BALANCE_TRANSFER',$msg);

        //receiver
        $this->userPushNotification($receiver, 'RECEIVER_NOTIFY_BALANCE_TRANSFER', $msg, $userAction);
        $this->userFirebasePushNotification($receiver, 'RECEIVER_NOTIFY_BALANCE_TRANSFER', $msg, route('user.dashboard'));
        $this->sendMailSms($receiver,'RECEIVER_NOTIFY_BALANCE_TRANSFER',$msg);

        $this->adminPushNotification('ADMIN_NOTIFY_BALANCE_TRANSFER', $msg, $actionAdmin);
        $this->adminFirebasePushNotification('ADMIN_NOTIFY_BALANCE_TRANSFER', $msg,route('admin.transaction'));

        $this->adminMail('ADMIN_NOTIFY_BALANCE_TRANSFER', [
            'send_user' => $user->fullname,
            'to_user' => $receiver->fullname,
            'amount' => currencyPosition($amount),
            'date' => $currentDate
        ]);
    }

    public function transaction()
    {
        $basic = basicControl();
        try {
            $array = [];
            $transactions = tap(auth()->user()->transaction()->orderBy('id', 'DESC')
                ->paginate(config('basic.paginate')), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['transactionId'] = $query->trx_id ?? null;
                    $array['color'] = ($query->trx_type == '+') ? 'success' : 'danger';
                    $array['amount'] = $query->trx_type . '' . getAmount($query->amount, $basic->fraction_number);
                    $array['currency'] = $basic->base_currency ?? null;
                    $array['symbol'] = $basic->currency_symbol ?? null;
                    $array['remarks'] = $query->remarks ?? null;
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A') ?? null;
                    return $array;
                });
            });

            if ($transactions) {
                return response()->json($this->withSuccess($transactions));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function transactionSearch(Request $request)
    {
        $basic = basicControl();
        $search = $request->all();
        $dateSearch = $request->datetrx;
        $date = preg_match("/^[0-9]{2,4}\-[0-9]{1,2}\-[0-9]{1,2}$/", $dateSearch);

        try {
            $array = [];

            $transactions = tap(Transaction::where('user_id', auth()->id())->with('user')
                ->when(@$search['transaction_id'], function ($query) use ($search) {
                    return $query->where('trx_id', 'LIKE', "%{$search['transaction_id']}%");
                })
                ->when(@$search['remark'], function ($query) use ($search) {
                    return $query->where('remarks', 'LIKE', "%{$search['remark']}%");
                })
                ->when($date == 1, function ($query) use ($dateSearch) {
                    return $query->whereDate("created_at", $dateSearch);
                })
                ->orderBy('id', 'DESC')
                ->paginate(config('basic.paginate')), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['transactionId'] = $query->trx_id ?? null;
                    $array['color'] = ($query->trx_type == '+') ? 'success' : 'danger';
                    $array['amount'] = $query->trx_type . '' . getAmount($query->amount, $basic->fraction_number);
                    $array['currency'] = $basic->base_currency ?? null;
                    $array['symbol'] = $basic->currency_symbol ?? null;
                    $array['remarks'] = $query->remarks ?? null;
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A') ?? null;
                    return $array;
                });
            });

            if ($transactions) {
                return response()->json($this->withSuccess($transactions));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function payoutHistory()
    {
        $basic = basicControl();
        try {
            $array = [];
            $payoutLogs = tap(Payout::whereUser_id(auth()->id())->where('status', '!=', 0)->latest()
                ->with('user', 'method')
                ->paginate($basic->paginate), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['transactionId'] = $query->trx_id ?? null;
                    $array['gateway'] = optional($query->method)->name ?? null;
                    $array['amount'] = getAmount($query->amount, $basic->fraction_number) . ' ' . $query->payout_currency_code;
                    $array['charge'] = getAmount($query->charge, $basic->fraction_number) . ' ' . $query->payout_currency_code;
                    $array['currency'] = $basic->base_currency ?? null;
                    $array['status'] = ($query->status == 1) ? 'Pending' : (($query->status == 2) ? 'Complete' : 'Cancel');
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A') ?? null;
                    $array['adminFeedback'] = $query->feedback ?? null;
                    $array['paymentInformation'] = [];
                    if ($query->information) {
                        foreach ($query->information as $key => $info) {
                            $array['paymentInformation'][$key] = $info->field_name ?? $info->fieldValue;
                        }
                    }
                    return $array;
                });
            });

            if ($payoutLogs) {
                return response()->json($this->withSuccess($payoutLogs));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function payoutHistorySearch(Request $request)
    {
        $basic = basicControl();
        $search = $request->all();

        $dateSearch = $request->date_time;
        $date = preg_match("/^[0-9]{2,4}\-[0-9]{1,2}\-[0-9]{1,2}$/", $dateSearch);

        try {
            $array = [];
            $payoutLogs = tap(Payout::orderBy('id', 'DESC')->where('user_id', auth()->id())
                ->where('status', '!=', 0)
                ->when(isset($search['name']), function ($query) use ($search) {
                    return $query->where('trx_id', 'LIKE', $search['name']);
                })
                ->when($date == 1, function ($query) use ($dateSearch) {
                    return $query->whereDate("created_at", $dateSearch);
                })
                ->when(isset($search['status']), function ($query) use ($search) {
                    return $query->where('status', $search['status']);
                })
                ->with('user', 'method')
                ->paginate(config('basic.paginate')), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['transactionId'] = $query->trx_id ?? null;
                    $array['gateway'] = optional($query->method)->name ?? null;
                    $array['amount'] = getAmount($query->amount, $basic->fraction_number) . ' ' . $query->payout_currency_code;
                    $array['charge'] = getAmount($query->charge, $basic->fraction_number) . ' ' . $query->payout_currency_code;
                    $array['currency'] = $basic->base_currency ?? null;
                    $array['status'] = ($query->status == 1) ? 'Pending' : (($query->status == 2) ? 'Complete' : 'Cancel');
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A') ?? null;
                    $array['adminFeedback'] = $query->feedback ?? null;
                    $array['paymentInformation'] = [];
                    if ($query->information) {
                        foreach ($query->information as $key => $info) {
                            $array['paymentInformation'][$key] = $info->field_name ?? $info->fieldValue;
                        }
                    }
                    return $array;
                });
            });

            if ($payoutLogs) {
                return response()->json($this->withSuccess($payoutLogs));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function referral()
    {
        try {
            $data['referralLink'] = route('register.sponsor', [Auth::user()->username]);
            $data['referrals'] = getLevelUser(auth()->id());
            $data['levelCount'] = count($data['referrals']);
            if (empty($data['referrals'])) {
                $data['referrals'] = [
                    "1" => []
                ];
            }
            if ($data) {
                return response()->json($this->withSuccess($data));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function referralBonus()
    {
        $basic = basicControl();
        try {
            $array = [];
            $transactions = tap(auth()->user()->referralBonusLog()->latest()->with('bonusBy:id,firstname,lastname')
                ->paginate($basic->paginate), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['bonusFrom'] = optional($query->bonusBy)->fullname ?? null;
                    $array['amount'] = getAmount($query->amount, $basic->fraction_number) . ' ' . $basic->base_currency;
                    $array['remarks'] = $query->remarks;
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A') ?? null;
                    return $array;
                });
            });

            if ($transactions) {
                return response()->json($this->withSuccess($transactions));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function referralBonusSearch(Request $request)
    {
        $search = $request->all();
        $dateSearch = $request->datetrx;
        $date = preg_match("/^[0-9]{2,4}\-[0-9]{1,2}\-[0-9]{1,2}$/", $dateSearch);
        $basic = basicControl();

        try {
            $array = [];
            $transactions = tap(auth()->user()->referralBonusLog()->latest()->with('bonusBy:id,firstname,lastname')
                ->when(isset($search['search_user']), function ($query) use ($search) {
                    return $query->whereHas('bonusBy', function ($q) use ($search) {
                        $q->where(DB::raw('concat(firstname, " ", lastname)'), 'LIKE', "%{$search['search_user']}%")
                            ->orWhere('firstname', 'LIKE', '%' . $search['search_user'] . '%')
                            ->orWhere('lastname', 'LIKE', '%' . $search['search_user'] . '%')
                            ->orWhere('username', 'LIKE', '%' . $search['search_user'] . '%');
                    });
                })
                ->when($date == 1, function ($query) use ($dateSearch) {
                    return $query->whereDate("created_at", $dateSearch);
                })
                ->paginate($basic->paginate), function ($paginatedInstance) use ($array, $basic) {
                return $paginatedInstance->getCollection()->transform(function ($query) use ($array, $basic) {
                    $array['bonusFrom'] = optional($query->bonusBy)->fullname ?? null;
                    $array['amount'] = getAmount($query->amount, $basic->fraction_number) . ' ' . $basic->base_currency;
                    $array['remarks'] = $query->remarks;
                    $array['time'] = dateTime($query->created_at, 'd M Y h:i A') ?? null;
                    return $array;
                });
            });

            if ($transactions) {
                return response()->json($this->withSuccess($transactions));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function badge()
    {
        $basic = basicControl();
        try {
            $allBadges = Ranking::select(['rank_icon', 'rank_lavel', 'driver','description', 'min_invest', 'min_deposit', 'min_earning'])
                ->orderBy('sort_by', 'ASC')->get()->map(function ($query) use ($basic) {
                    $query->rank_icon = getFile($query->driver , $query->rank_icon);
                    $query->min_invest = $basic->currency_symbol . '' . getAmount($query->min_invest);
                    $query->min_deposit = $basic->currency_symbol . '' . getAmount($query->min_deposit);
                    $query->min_earning = $basic->currency_symbol . '' . getAmount($query->min_earning);
                    $query->is_current_rank = false;
                    if (isset(auth()->user()->last_lavel) && auth()->user()->last_lavel == $query->rank_lavel) {
                        $query->is_current_rank = true;
                    }
                    return $query;
                });

            if ($allBadges) {
                return response()->json($this->withSuccess($allBadges));
            } else {
                return response()->json($this->withErrors('No data found'));
            }
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

    public function planBuyWallet(Request $request)
    {
        $validateUser = Validator::make($request->all(),
            [
                'balance_type' => 'required|in:balance,interest_balance',
                'amount' => 'required|numeric|gt:0',
                'plan_id' => 'required',
            ]);

        if ($validateUser->fails()) {
            return response()->json($this->withErrors(collect($validateUser->errors())->collapse()));
        }

        $user = auth()->user();
        $plan = ManagePlan::where('id', $request->plan_id)->where('status', 1)->first();
        if (!$plan) {
            return response()->json($this->withErrors('Invalid Plan Request'));
        }

        $timeManage = ManageTime::where('time', $plan->schedule)->first();
        if (!$timeManage) {
            return response()->json($this->withErrors('This investment plan is temporarily unavailable. Please try again later.'));
        }

        $balance_type = $request->balance_type;
        $amount = $request->amount;
        $basic = basicControl();

        if ($plan->fixed_amount == '0' && $amount < $plan->minimum_amount) {
            return response()->json($this->withErrors("Invest Limit " . $plan->price));
        } elseif ($plan->fixed_amount == '0' && $amount > $plan->maximum_amount) {
            return response()->json($this->withErrors("Invest Limit " . $plan->price));
        } elseif ($plan->fixed_amount != '0' && $amount != $plan->fixed_amount) {
            return response()->json($this->withErrors("Please invest " . $plan->price));
        }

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

            try {
            if ($basic->investment_commission == 1) {
                DistributeBonus::dispatch($user, $amount, 'invest');
            }

            $msg = [
                'username' => $user->username,
                'amount' => currencyPosition($amount),
                'currency' => $basic->currency_symbol,
                'plan_name' => $plan->name
            ];

            $actionAdmin = [
                "name" => $user->firstname . ' ' . $user->lastname,
                "image" => getFile($user->image_driver, $user->image),
                "link" => "#",
                "icon" => "fas fa-ticket-alt text-white"
            ];
            $userAction = [
                "link" => route('user.invest-history'),
                "icon" => "fa fa-money-bill-alt "
            ];
            $this->adminMail('PLAN_PURCHASE_NOTIFY_TO_ADMIN', $msg);
            $this->adminPushNotification('PLAN_PURCHASE_NOTIFY_TO_ADMIN', $msg, $actionAdmin);
            $this->adminFirebasePushNotification('PLAN_PURCHASE_NOTIFY_TO_ADMIN', $msg, '#');

            $this->userPushNotification($user, 'PLAN_PURCHASE_NOTIFY_TO_USER', $msg, $userAction);
            $this->userFirebasePushNotification($user, 'PLAN_PURCHASE_NOTIFY_TO_USER', $msg,  route('user.invest-history'));

            $this->sendMailSms($user, 'PLAN_PURCHASE_NOTIFY_TO_USER', $msg);
            } catch (\Throwable $notificationException) {
                Log::warning('API investment purchase notifications failed.', ['exception' => $notificationException::class]);
            }

            return response()->json($this->withSuccess('Plan has been purchased successfully.'));
        } catch (\DomainException $exception) {
            return response()->json($this->withErrors($exception->getMessage()));
        } catch (\Throwable $exception) {
            Log::error('API investment purchase could not be completed.', [
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'exception' => $exception::class,
            ]);
            return response()->json($this->withErrors('We could not confirm this investment. Check your investment history before trying again.'), 500);
        }
    }

    public function dashboard()
    {
        $basic = basicControl();
        try {
            $user = auth()->user();
            $data['currency'] = $basic->currency_symbol;
            $data['mainBalance'] = getAmount($user->balance);
            $data['interestBalance'] = getAmount($user->interest_balance);
            $data['totalDeposit'] = getAmount($user->deposits()->whereStatus(1)->sum('amount'));
            $data['totalEarn'] = getAmount($user->transaction()->where('balance_type', 'interest_balance')->where('trx_type', '+')->sum('amount'));
            $data['totalPayout'] = getAmount($user->payout()->whereStatus(2)->sum('amount'));
            $data['totalReferralBonus'] = getAmount($user->referralBonusLog()->where('type', 'deposit')->sum('amount')) + getAmount($user->referralBonusLog()->where('type', 'invest')->sum('amount'));

            $roi = Investment::where('user_id', $user->id)
                ->selectRaw('SUM( amount ) AS totalInvestAmount')
                ->selectRaw('COUNT( id ) AS totalInvest')
                ->selectRaw('COUNT(CASE WHEN status = 0  THEN id END) AS completed')
                ->get()->makeHidden('nextPayment')->toArray();
            $data['roi'] = collect($roi)->collapse();

            $data['investComplete'] = getPercent($data['roi']['totalInvest'], $data['roi']['completed']);
            $data['ticket'] = SupportTicket::where('user_id', $user->id)->count();

            $user_rankings = Ranking::where('rank_lavel', $user->last_lavel)->first();
            $data['rankLevel'] = null;
            $data['rankName'] = null;
            $data['rankImage'] = null;

            if ($user_rankings) {
                $data['rankLevel'] = $user_rankings->rank_lavel;
                $data['rankName'] = $user_rankings->rank_name;
                $data['rankImage'] = getFile(config('location.rank.path') . $user_rankings->rank_icon);
            }
            $data['userImage'] = getFile($user->image_driver,$user->image );

            $array = [];

            $data['transaction'] = Transaction::where('user_id', $user->id)->orderBy('id', 'DESC')
                ->limit(10)->get()->map(function ($query) {
                    $array['amount'] = getAmount($query->amount, 2) ?? 0;
                    $array['charge'] = getAmount($query->charge, 2) ?? 0;
                    $array['trx_type'] = $query->trx_type;
                    $array['balance_type'] = $query->balance_type;
                    $array['remarks'] = $query->remarks;
                    $array['trx_id'] = $query->trx_id;
                    $array['time'] = $query->created_at;
                    return $array;
                });

            return $this->withSuccess($data);
        } catch (\Exception $e) {
            return $this->withErrors($e->getMessage());
        }
    }

    public function pusherConfig()
    {
        try {
            $data['apiKey'] = env('PUSHER_APP_KEY');
            $data['cluster'] = env('PUSHER_APP_CLUSTER');
            $data['channel'] = 'user-notification.' . Auth::id();
            $data['event'] = 'UserNotification';

            return $this->withSuccess($data);
        } catch (\Exception $e) {
            return $this->withErrors($e->getMessage());
        }
    }

    public function appConfig()
    {
        try {
            $basic = basicControl();
            $data['baseColor'] = $basic->app_color;
            $data['version'] = $basic->app_version;
            $data['appBuild'] = $basic->app_build;
            $data['isMajor'] = $basic->is_major;
            $data['paymentSuccessUrl'] = route('success');
            $data['paymentFailedUrl'] = route('failed');
            return response()->json($this->withSuccess($data));
        } catch (\Exception $exception) {
            return response()->json($this->withErrors($exception->getMessage()));
        }
    }

    public function appSteps()
    {
        try {
            $app_welcome = ContentDetails::with('content')
                ->whereHas('content', function ($query)  {
                    $query->where('name', 'app_steps');
                })
                ->get();
            $multipleContents = $app_welcome->where('content.name', 'app_steps')->where('content.type', 'multiple')->values()->map(function ($multipleContentData) {
                return collect($multipleContentData->description)->merge($multipleContentData->content->only('media'));
            });

            $data = [];

            foreach ($multipleContents as $key => $content) {
                $data[$key]['title'] = $content['title'];
                $data[$key]['description'] = $content['description'];
                $data[$key]['image'] = isset($content['media']->image)? getFile($content['media']->image->driver,$content['media']->image->path):null;
            }
            return response()->json($this->withSuccess($data));
        } catch (\Exception $exception) {
            return response()->json($this->withErrors($exception->getMessage()));
        }
    }

    public function language($id = null)
    {
        try {
            if (!$id) {
                $data['languages'] = Language::select(['id', 'name', 'short_name'])->where('status', 1)->get();
                return response()->json($this->withSuccess($data));
            }
            $lang = Language::where('status', 1)->find($id);
            if (!$lang) {
                return response()->json($this->withErrors('Record not found'));
            }

            $json = file_get_contents(resource_path('lang/') . $lang->short_name . '.json');
            if (empty($json)) {
                return response()->json($this->withErrors('File Not Found.'));
            }

            $json = json_decode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            return response()->json($this->withSuccess($json));
        } catch (\Exception $e) {
            return response()->json($this->withErrors($e->getMessage()));
        }
    }

}
