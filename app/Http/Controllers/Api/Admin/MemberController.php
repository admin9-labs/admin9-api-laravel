<?php

namespace App\Http\Controllers\Api\Admin;

use App\Actions\Admin\ManageMember;
use App\Http\Controllers\Controller;
use App\Http\Filters\MemberFilter;
use App\Http\Requests\Admin\InvalidateMemberSessionsRequest;
use App\Http\Requests\Admin\ListMembersRequest;
use App\Http\Requests\Admin\ResetMemberPasswordRequest;
use App\Http\Requests\Admin\StoreMemberRequest;
use App\Http\Requests\Admin\UpdateMemberRequest;
use App\Http\Requests\Admin\UpdateMemberStatusRequest;
use App\Http\Resources\Admin\MemberResource;
use App\Http\Resources\Admin\MemberResourceCollection;
use App\Models\Member;
use App\Models\User;

class MemberController extends Controller
{
    public function __construct(private ManageMember $manageMember) {}

    public function index(ListMembersRequest $request): MemberResourceCollection
    {
        return new MemberResourceCollection(
            Member::query()
                ->filter(MemberFilter::class, $request->validated())
                ->paginate(...$request->pagination())
        );
    }

    public function store(StoreMemberRequest $request): MemberResource
    {
        /** @var User $actor */
        $actor = $request->user('admin');
        $member = $this->manageMember->create($request->validated(), $actor);

        return MemberResource::make($member);
    }

    public function show(Member $member): MemberResource
    {
        return MemberResource::make($member);
    }

    /**
     * Update member profile fields.
     *
     * Do not submit password, password_confirmation, is_active or auth_version here.
     * Use the password, status and session operations for those changes.
     */
    public function update(UpdateMemberRequest $request, Member $member): MemberResource
    {
        /** @var User $actor */
        $actor = $request->user('admin');
        $member = $this->manageMember->update($member, $request->validated(), $actor);

        return MemberResource::make($member);
    }

    public function updateStatus(UpdateMemberStatusRequest $request, Member $member): MemberResource
    {
        /** @var User $actor */
        $actor = $request->user('admin');
        $member = $this->manageMember->updateStatus($member, (bool) $request->validated('is_active'), $actor);

        return MemberResource::make($member);
    }

    public function resetPassword(ResetMemberPasswordRequest $request, Member $member): MemberResource
    {
        /** @var User $actor */
        $actor = $request->user('admin');
        $member = $this->manageMember->resetPassword($member, $request->validated('password'), $actor);

        return MemberResource::make($member)->withMessage('password reset');
    }

    public function invalidateSessions(InvalidateMemberSessionsRequest $request, Member $member): MemberResource
    {
        /** @var User $actor */
        $actor = $request->user('admin');
        $member = $this->manageMember->invalidateSessions($member, $actor);

        return MemberResource::make($member)->withMessage('sessions invalidated');
    }
}
