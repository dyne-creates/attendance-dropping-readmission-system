<div class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-gray-950/70 p-4"
     role="presentation">
    <section class="modal-panel relative w-full max-w-lg p-6 shadow-2xl"
             role="dialog" aria-modal="true" aria-labelledby="student-onboarding-heading">
        <div class="space-y-5">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wider text-rose-600">Required to continue</p>
                <h2 id="student-onboarding-heading" class="mt-1 text-xl font-semibold">Complete your student profile</h2>
                <p class="muted mt-2 text-sm">Choose your honorific and provide your parent or guardian's contact information.</p>
            </div>

            <form method="POST" action="{{ route('student.honorifics.store') }}" class="space-y-4">
                @csrf

                <div>
                    <label for="student-honorifics" class="field-label">Honorific</label>
                    <select id="student-honorifics" name="honorifics" required class="field mt-1">
                        <option value="">Select an honorific</option>
                        @foreach (['Mr.', 'Ms.', 'Mx.', 'Other'] as $honorific)
                            <option value="{{ $honorific }}" @selected(old('honorifics', $student->honorifics) === $honorific)>
                                {{ $honorific }}
                            </option>
                        @endforeach
                    </select>
                    @error('honorifics')
                        <p class="field-error mt-1" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="guardian-full-name" class="field-label">Parent / guardian name</label>
                    <input id="guardian-full-name" name="guardian_full_name" type="text" maxlength="150" required autocomplete="name"
                           value="{{ old('guardian_full_name', $guardian?->full_name) }}" class="field mt-1">
                    @error('guardian_full_name')
                        <p class="field-error mt-1" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="guardian-relationship" class="field-label">Relationship</label>
                    <input id="guardian-relationship" name="guardian_relationship" type="text" maxlength="50" required
                           value="{{ old('guardian_relationship', $guardian?->relationship) }}" class="field mt-1">
                    @error('guardian_relationship')
                        <p class="field-error mt-1" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="guardian-email" class="field-label">Parent / guardian email</label>
                    <input id="guardian-email" name="guardian_email" type="email" maxlength="255" required
                           autocomplete="email" value="{{ old('guardian_email', $guardian?->email) }}" class="field mt-1">
                    @error('guardian_email')
                        <p class="field-error mt-1" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="guardian-phone-number" class="field-label">Contact number</label>
                    <input id="guardian-phone-number" name="guardian_phone_number" type="tel" maxlength="20" required
                           autocomplete="tel" value="{{ old('guardian_phone_number', $guardian?->phone_number) }}" class="field mt-1">
                    @error('guardian_phone_number')
                        <p class="field-error mt-1" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex justify-end">
                    <button type="submit" class="btn btn-primary">Save profile and continue</button>
                </div>
            </form>
        </div>
    </section>
</div>
