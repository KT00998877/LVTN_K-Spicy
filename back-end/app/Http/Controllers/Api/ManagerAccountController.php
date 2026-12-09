<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\{User, Role, AuthAuditLog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ManagerAccountController extends Controller
{
    public const ROLES = ['CUSTOMER' => 'Khách hàng', 'WAITER' => 'Phục vụ', 'KITCHEN' => 'Bếp', 'CASHIER' => 'Thu ngân', 'SHIPPER' => 'Giao hàng', 'MANAGER' => 'Quản lí'];
    private function row(User $u): array { return ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'is_active' => $u->is_active, 'cod_blocked' => (bool) $u->cod_blocked, 'cod_penalty_pending' => (bool) $u->cod_penalty_pending, 'can_edit_daily_stock' => (bool) $u->can_edit_daily_stock, 'can_close_daily_stock' => (bool) $u->can_close_daily_stock, 'can_report_sold_out' => (bool) $u->can_report_sold_out, 'roles' => $u->roles->pluck('code'), 'created_at' => $u->created_at?->toIso8601String()]; }
    public function index(Request $request) {
        $data = $request->validate(['search' => ['nullable','string','max:150'], 'role' => ['nullable',Rule::in(array_keys(self::ROLES))], 'active' => ['nullable','in:0,1'], 'staff' => ['nullable','in:0,1']]);
        $q = User::with('roles');
        if (!empty($data['search'])) $q->where(fn ($q) => $q->where('name','like','%'.$data['search'].'%')->orWhere('email','like','%'.$data['search'].'%')->orWhere('phone','like','%'.$data['search'].'%'));
        if (!empty($data['role'])) $q->whereHas('roles', fn ($q) => $q->where('code',$data['role']));
        if (($data['staff'] ?? null) === '1') $q->whereHas('roles', fn ($q) => $q->whereIn('code', ['WAITER', 'KITCHEN', 'CASHIER', 'SHIPPER', 'MANAGER']));
        if (isset($data['active'])) $q->where('is_active',(bool)$data['active']);
        $rows = $q->orderByDesc('id')->paginate(20);
        $rows->getCollection()->transform(fn ($u) => $this->row($u));
        return response()->json($rows);
    }
    public function save(Request $request, ?int $id = null) {
        $data = $request->validate(['name' => ['required','string','max:100'], 'email' => ['required','email','max:150',Rule::unique('users')->ignore($id)],
            'phone' => ['nullable','string','max:20',Rule::unique('users')->ignore($id)], 'is_active' => ['required','boolean'],
            'role' => ['required',Rule::in(array_keys(self::ROLES))], 'cod_blocked' => ['sometimes', 'boolean'], 'can_edit_daily_stock' => ['sometimes', 'boolean'], 'can_close_daily_stock' => ['sometimes', 'boolean'], 'can_report_sold_out' => ['sometimes', 'boolean'], 'password' => [$id ? 'nullable' : 'required','confirmed',Password::min(8)->letters()->numbers(),'max:128']]);
        return DB::transaction(function () use ($request,$data,$id) {
            // Serialize role changes, including concurrent attempts to remove managers.
            $manager = Role::firstOrCreate(['code'=>'MANAGER'],['name'=>self::ROLES['MANAGER']]);
            Role::whereKey($manager->id)->lockForUpdate()->first();
            $u = $id ? User::lockForUpdate()->findOrFail($id) : new User;
            $oldRoles = $id ? $u->roles()->pluck('code')->all() : [];
            $isCustomer = in_array('CUSTOMER', $oldRoles, true);
            if ($id && ($isCustomer || $data['role'] === 'CUSTOMER') && $request->filled('password')) {
                throw ValidationException::withMessages(['password' => 'Khách hàng tự đặt lại mật khẩu từ email của mình.']);
            }
            if ($isCustomer && $data['email'] !== $u->email) {
                throw ValidationException::withMessages(['email' => 'Chỉ khách hàng mới có thể đổi email của tài khoản này.']);
            }
            if ($isCustomer && $data['role'] !== 'CUSTOMER') {
                throw ValidationException::withMessages(['role' => 'Không thể thay đổi vai trò của tài khoản khách hàng.']);
            }
            if ($id === $request->user()->id && (!$data['is_active'] || $oldRoles !== [$data['role']])) throw ValidationException::withMessages(['role'=>'Không tự khóa hoặc thay đổi vai trò của tài khoản đang đăng nhập.']);
            if (in_array('MANAGER',$oldRoles) && (!$data['is_active'] || $data['role'] !== 'MANAGER') && !User::where('id','!=',$id)->where('is_active',true)->whereHas('roles',fn($q)=>$q->where('code','MANAGER'))->exists()) throw ValidationException::withMessages(['role'=>'Phải giữ ít nhất một tài khoản quản lí hoạt động.']);
            $oldPermissions = collect(['can_edit_daily_stock', 'can_close_daily_stock', 'can_report_sold_out'])->mapWithKeys(fn ($key) => [$key => (bool) $u->{$key}])->all();
            $changed = !$isCustomer && $oldRoles !== [$data['role']];
            $emailChanged = $id && $u->email !== $data['email'];
            $u->fill(collect($data)->only(['name','email','phone','is_active'])->all());
            if ($data['role'] === 'CUSTOMER' && array_key_exists('cod_blocked', $data)) {
                $u->cod_blocked = (bool) $data['cod_blocked'];
            }
            foreach (['can_edit_daily_stock', 'can_close_daily_stock', 'can_report_sold_out'] as $key) {
                $u->{$key} = $data['role'] === 'KITCHEN' && (bool) ($data[$key] ?? false);
            }
            if ($u->can_close_daily_stock) $u->can_edit_daily_stock = true;
            $permissionsChanged = collect($oldPermissions)->contains(fn ($value, $key) => $value !== (bool) $u->{$key});
            if (!empty($data['password'])) { $u->password = $data['password']; $u->password_changed_at = now(); $u->failed_login_count = 0; $u->locked_until = null; }
            if ($emailChanged) $u->email_verified_at = null;
            $u->save();
            $role = Role::firstOrCreate(['code'=>$data['role']],['name'=>self::ROLES[$data['role']]]);
            if (!$isCustomer) $u->roles()->sync([$role->id=>['assigned_at'=>now()]]);
            if ($changed || $permissionsChanged || !$u->is_active || !empty($data['password']) || $emailChanged) $u->tokens()->delete();
            AuthAuditLog::create(['user_id'=>$u->id,'event'=>$id ? 'manager_account_updated' : 'manager_account_created','identifier'=>$u->email,'ip_address'=>$request->ip(),'success'=>true,
                'metadata'=>['actor_id'=>$request->user()->id,'roles_before'=>$oldRoles,'role_after'=>$data['role'],'active'=>$u->is_active,'password_reset'=>!empty($data['password'])]]);
            return response()->json(['data'=>$this->row($u->fresh('roles'))],$id ? 200 : 201);
        });
    }
    public function roles() {
        $scopes = ['SHIPPER'=>['Khu vực giao hàng riêng (chưa triển khai phân công đơn)'], 'CUSTOMER'=>['Thực đơn khách hàng','Đặt món trực tuyến','Tài khoản cá nhân'], 'WAITER'=>['Sơ đồ bàn','Đơn phục vụ','Thanh toán tại bàn','Yêu cầu xuất hóa đơn'], 'KITCHEN'=>['Hàng đợi món','Tiến độ chế biến','Nhắc phục vụ bưng món'], 'CASHIER'=>['Hóa đơn và thanh toán','Đặt bàn','Báo cáo doanh thu ngày'], 'MANAGER'=>['Tổng quan và báo cáo','Thực đơn','Kho và nguyên liệu','Đơn hàng và hóa đơn','Tài khoản và phân quyền']];
        return response()->json(['data'=>collect(self::ROLES)->map(fn($name,$code)=>['code'=>$code,'name'=>$name,'scopes'=>$scopes[$code],'users_count'=>User::whereHas('roles',fn($q)=>$q->where('code',$code))->count()])->values()]);
    }
}
