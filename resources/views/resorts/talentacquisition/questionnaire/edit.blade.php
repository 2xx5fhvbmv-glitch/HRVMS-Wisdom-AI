@extends('resorts.layouts.app')
@section('page_tab_title' ,$page_title)
    @if ($message = Session::get('success'))
        <div class="alert alert-success">
            <p>{{ $message }}</p>
        </div>
    @endif

@section('content')
    <div class="body-wrapper pb-5">
        <div class="container-fluid">
            <div class="page-hedding">
                <div class="row justify-content-between g-3">
                    <div class="col-auto">
                        <div class="page-title">
                            <span>Talent Acquisition</span>
                            <h1>{{ $page_title }}</h1>

                        </div>
                    </div>
                </div>
            </div>
            <form id="StoreQuestionnaire">
    @csrf
                <div class="card">
                    <div class="card-title">
                        <h3>Add Questionnaire For Interview</h3>
                    </div>
                    <div class="AppendHerer">
                        <div class="talentAc-main talentAcQues-block">
                            <div class="talentAc-block mb-3">
                                <input type="hidden" name="editQuestionnaire_id" value="{{$Questionnaire->id}}" >
                                <div class="title mb-2">
                                    <h5></h5>
                                     </div>
                                    <div class="row g-md-4 g-3">

                                        <div class="col-lg-4 col-sm-6">
                                            <select class="form-select dd-native-select ResortDivision   ResortDivision" required data-id="1" name="ResortDivision" id="ResortDivision" aria-label="Default select example">
                                                <option></option>

                                                @if($ResortDivision->isNotEmpty())

                                                    @foreach ($ResortDivision as $d)
                                                        <option value="{{$d->id}}" {{ (isset($Questionnaire->Division_id) && $d->id == $Questionnaire->Division_id) ? 'selected' : '' }}>{{ $d->name}}</option>
                                                    @endforeach
                                                @endif

                                            </select>
                                            @php $selectedDivision = (isset($Questionnaire->Division_id) && $ResortDivision->isNotEmpty()) ? $ResortDivision->firstWhere('id', $Questionnaire->Division_id) : null; @endphp
                                            <div class="dd" data-target="#ResortDivision">
                                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                    <span class="dd-lbl">{{ $selectedDivision->name ?? 'Select Division' }}</span>
                                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                                </button>
                                                <div class="dd-panel" role="listbox" aria-label="Division">
                                                    <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a division…"></div>
                                                    <div class="dd-scroll">
                                                        <div class="dd-item{{ $selectedDivision ? '' : ' active' }}" role="option" data-value=""><span class="dd-nm">Select Division</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                        @if($ResortDivision->isNotEmpty())
                                                            @foreach ($ResortDivision as $d)
                                                            <div class="dd-item{{ (isset($Questionnaire->Division_id) && $d->id == $Questionnaire->Division_id) ? ' active' : '' }}" role="option" data-value="{{ $d->id }}"><span class="dd-nm">{{ $d->name }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                            @endforeach
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-lg-4 col-sm-6">
                                            <select class="form-select dd-native-select Department Department" required  data-id="1" name="Department" id="Department"  aria-label="Default select example">
                                                <option selected>Select Department</option>
                                                @if($ResortDpartments->isNotEmpty())

                                                    @foreach ($ResortDpartments as $d)
                                                        <option value="{{$d->id}}" {{ (isset($Questionnaire->Department_id) && $d->id == $Questionnaire->Department_id) ? 'selected' : '' }}>{{ $d->name}}</option>
                                                    @endforeach
                                                @endif
                                            </select>
                                            @php $selectedDept = (isset($Questionnaire->Department_id) && $ResortDpartments->isNotEmpty()) ? $ResortDpartments->firstWhere('id', $Questionnaire->Department_id) : null; @endphp
                                            <div class="dd" data-target="#Department">
                                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                    <span class="dd-lbl">{{ $selectedDept->name ?? 'Select Department' }}</span>
                                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                                </button>
                                                <div class="dd-panel" role="listbox" aria-label="Department">
                                                    <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a department…"></div>
                                                    <div class="dd-scroll">
                                                        <div class="dd-item{{ $selectedDept ? '' : ' active' }}" role="option" data-value="Select Department"><span class="dd-nm">Select Department</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                        @if($ResortDpartments->isNotEmpty())
                                                            @foreach ($ResortDpartments as $d)
                                                            <div class="dd-item{{ (isset($Questionnaire->Department_id) && $d->id == $Questionnaire->Department_id) ? ' active' : '' }}" role="option" data-value="{{ $d->id }}"><span class="dd-nm">{{ $d->name }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                            @endforeach
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-lg-4 col-sm-6">
                                            <select class="form-select dd-native-select Position" data-id="1" required name="Position"  id="Position" aria-label="Default select example">
                                                <option selected>Select Position</option>
                                                @if($ResortPositions->isNotEmpty())
                                                    @foreach ($ResortPositions as $d)
                                                        <option value="{{$d->id}}" {{ (isset($Questionnaire->Position_id) && $d->id == $Questionnaire->Position_id) ? 'selected' : '' }}>{{ $d->position_title}}</option>
                                                    @endforeach
                                                @endif
                                            </select>
                                            @php $selectedPos = (isset($Questionnaire->Position_id) && $ResortPositions->isNotEmpty()) ? $ResortPositions->firstWhere('id', $Questionnaire->Position_id) : null; @endphp
                                            <div class="dd" data-target="#Position">
                                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                    <span class="dd-lbl">{{ $selectedPos->position_title ?? 'Select Position' }}</span>
                                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                                </button>
                                                <div class="dd-panel" role="listbox" aria-label="Position">
                                                    <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a position…"></div>
                                                    <div class="dd-scroll">
                                                        <div class="dd-item{{ $selectedPos ? '' : ' active' }}" role="option" data-value="Select Position"><span class="dd-nm">Select Position</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                        @if($ResortPositions->isNotEmpty())
                                                            @foreach ($ResortPositions as $d)
                                                            <div class="dd-item{{ (isset($Questionnaire->Position_id) && $d->id == $Questionnaire->Position_id) ? ' active' : '' }}" role="option" data-value="{{ $d->id }}"><span class="dd-nm">{{ $d->position_title }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                            @endforeach
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                    </div>

                            </div>
                            <div class="row g-md-4 g-3 ">
                                <div class="col-lg-3 col-sm-6 align-items-left">
                                        <select class="form-select dd-native-select que_type" name="que_type" id="que_type" data-id="1" aria-label="Default select example">
                                            <option selected></option>
                                            <option value="text">Text</option>
                                            <option value="multiple">Check Box Button</option>
                                            <option value="Radio">Radio Button</option>
                                        </select>
                                        <div class="dd" data-target="#que_type">
                                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                <span class="dd-lbl">Select Question Type</span>
                                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                            </button>
                                            <div class="dd-panel" role="listbox" aria-label="Question Type">
                                                <div class="dd-scroll">
                                                    <div class="dd-item active" role="option" data-value=""><span class="dd-nm">Select Question Type</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    <div class="dd-item" role="option" data-value="text"><span class="dd-nm">Text</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    <div class="dd-item" role="option" data-value="multiple"><span class="dd-nm">Check Box Button</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    <div class="dd-item" role="option" data-value="Radio"><span class="dd-nm">Radio Button</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-lg-3 col-sm-6 align-items-left">
                                        <button  type="button" class="btn ta-btn-secondary btn-sm add-btn AddMore">Add More</button>
                                    </div>
                            </div>
                            @if($Questionnaire->questionnaireChildren->isNotEmpty())
                                @php
                                    $iteration= 1;

                                @endphp

                                @foreach ($Questionnaire->questionnaireChildren as $item)
                                    <div class="talentAc-block mb-3" id="remove_id_{{$iteration}}">
                                        <div class="title mb-2">
                                            <h5>QUESTION {{$iteration}}</h5>
                                            <button type="button" class="btn ta-btn-critical btn-sm remove-btn"  data-id="{{$iteration}}">Remove</button>
                                        </div>
                                        @if($item->questionType == 'multiple')
                                            <div class="col-12 select_option select_multiple" style="">
                                                <div class="row gx-md-4 gx-3 g-2">
                                                    <div class="col-md-6">
                                                        <input type="text" class="form-control" value="{{$item->Question}}" placeholder="Question" name="AddQuestion[{{$iteration}}][]" fdprocessedid="bjkgk">
                                                    </div>
                                                    @php
                                                        $options = json_decode($item->options);
                                                            $multipleCount = is_countable($options) ? count($options) : 0;
                                                            $m_iteration = 1;
                                                    @endphp
                                                    <div class="col-lg-5 col-md-4 col-sm-10">
                                                        <input type="number" class="form-control total-options" value="{{ $multipleCount }}"  data-id="{{$iteration}}"
                                                        placeholder="Total option number">

                                                            @if(!empty($options))
                                                                <ol class="listingNo-wrapper wrapper_{{$iteration}} mt-2 ">

                                                                    @foreach($options as $option)
                                                                            <li><input type="text" class="form-control" name="CheckBoxOption[{{$iteration}}][]" value="{{$option}}" placeholder="Check Box  Option {{$iteration}}" fdprocessedid="3bx02"></li>
                                                                    @endforeach
                                                                </ol>
                                                            @endif
                                                    </div>
                                                    <div class="col-lg-1 col-md-2 col-sm-2">
                                                        <input type="number" name="ans[]" value={{ $item->ans }} required class="form-control total-options_{{$iteration}}"
                                                        placeholder="Ans No">
                                                    </div>
                                                </div>
                                            </div>
                                        @elseif($item->questionType == 'Radio')
                                            <div class="col-12 select_option select_multiple" style="">
                                                <div class="row gx-md-4 gx-3 g-2">
                                                    <div class="col-md-6">
                                                        <input type="text" class="form-control" placeholder="Question"  value="{{$item->Question}}" name="AddQuestion[{{$iteration}}][]" fdprocessedid="bjkgk">
                                                    </div>
                                                    @php
                                                            $options = json_decode($item->options);
                                                            $RadioCount = is_countable($options) ? count($options) : 0;
                                                            $m_iteration = 1;
                                                    @endphp
                                                    <div class="col-lg-5 col-md-4 col-sm-10">
                                                        <input type="number" class="form-control total-options" data-id="{{$iteration}}"
                                                        placeholder="Total Radio option number" required>
                                                        @if(!empty($options))
                                                        <ol class="listingNo-wrapper wrapper_{{$iteration}} mt-2 ">

                                                            @foreach($options as $option)
                                                                    <li><input type="text" class="form-control"  value="{{ $RadioCount }}" name="CheckBoxOption[{{$iteration}}][]" value="{{$option}}" placeholder="Check Box  Option {{$iteration}}" fdprocessedid="3bx02"></li>
                                                            @endforeach
                                                        </ol>
                                                    @endif
                                                    </div>
                                                    <div class="col-lg-1 col-md-2 col-sm-2">
                                                        <input type="number" name="ans[]" required class="form-control total-options_{{$iteration}}"
                                                        placeholder="Ans No">
                                                    </div>
                                                </div>
                                            </div>
                                        @else


                                            <div class="col-12 select_option select_text " data-id="{{$iteration}}">

                                                <input type="text" value="{{$item->Question}}" class="form-control" placeholder="Question" name="AddQuestion[{{$iteration}}][]" fdprocessedid="bjkgk">
                                            </div>
                                        @endif



                                    </div>
                                    @php
                                        $iteration++;
                                    @endphp
                                @endforeach
                            @endif
                        </div>

                    </div>
                    <div class="form-check form-switch form-switchTheme videoQuestions-switch mb-4">
                        <input class="form-check-input" type="checkbox" @if($Questionnaire->video == "Yes") checked  @endif name="video" role="switch" id="flexSwitchCheckDefault" @if($Questionnaire->video == 1) checked @endif>
                        <label class="form-check-label" for="flexSwitchCheckDefault">VIDEO QUESTIONS</label>
                    </div>


                    <div class="videoQuestions-main @if($Questionnaire->video != "Yes") d-none  @endif ">
                        @if($Questionnaire->questionnaireVideo->isNotEmpty())
                            @foreach ($Questionnaire->questionnaireVideo as $v )
                                <div class="videoQuestions-block mb-3">

                                    <div class=" mb-2 d-flex justify-content-between align-items-center">
                                        <h6>Language 1</h6>
                                        <a href="#" class="btn ta-btn-secondary btn-sm addVideo-btn">Add More</a>
                                    </div>
                                    <div class="row  AppendVideoHerer g-md-4 g-3">
                                        <div class=" col-sm-6">
                                            <select class="form-select dd-native-select" name="language[]" id="Language_1" aria-label="Default select example">
                                                <option > </option>
                                                @if($ResortLanguages->isNotEmpty())
                                                    <optgroup label="Organization Languages">
                                                    @foreach ($ResortLanguages as $l)
                                                    <option value="{{$l->id}}" {{$l->id == $v->lang_id ? 'selected' : '' }}>{{ $l->name}}</option>
                                                    @endforeach
                                                    </optgroup>
                                                @endif
                                                @if(!empty($foreignLanguages))
                                                    <optgroup label="Foreign Languages">
                                                    @foreach ($foreignLanguages as $flKey => $flLabel)
                                                    <option value="foreign_{{$flKey}}" {{ $v->foreign_language == $flKey ? 'selected' : '' }}>{{$flLabel}}</option>
                                                    @endforeach
                                                    </optgroup>
                                                @endif
                                            </select>
                                            @php
                                                $selectedLang = $ResortLanguages->isNotEmpty() ? $ResortLanguages->firstWhere('id', $v->lang_id) : null;
                                                $selectedForeignLabel = (!$selectedLang && !empty($foreignLanguages) && $v->foreign_language && isset($foreignLanguages[$v->foreign_language])) ? $foreignLanguages[$v->foreign_language] : null;
                                            @endphp
                                            <div class="dd" data-target="#Language_1">
                                                <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                    <span class="dd-lbl">{{ $selectedLang->name ?? $selectedForeignLabel ?? 'Select Language' }}</span>
                                                    <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                                </button>
                                                <div class="dd-panel" role="listbox" aria-label="Language">
                                                    <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a language…"></div>
                                                    <div class="dd-scroll">
                                                        <div class="dd-item{{ ($selectedLang || $selectedForeignLabel) ? '' : ' active' }}" role="option" data-value=""><span class="dd-nm">Select Language</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                        @if($ResortLanguages->isNotEmpty())
                                                            @foreach ($ResortLanguages as $l)
                                                            <div class="dd-item{{ $l->id == $v->lang_id ? ' active' : '' }}" role="option" data-value="{{ $l->id }}"><span class="dd-nm">{{ $l->name }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                            @endforeach
                                                        @endif
                                                        @if(!empty($foreignLanguages))
                                                            @foreach ($foreignLanguages as $flKey => $flLabel)
                                                            <div class="dd-item{{ $v->foreign_language == $flKey ? ' active' : '' }}" role="option" data-value="foreign_{{ $flKey }}"><span class="dd-nm">{{ $flLabel }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                            @endforeach
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div class=" col-sm-6">
                                            <input type="text" class="form-control" value="{{$v->VideoQuestion}}" placeholder="Question" name="VideoQuestion[]">
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        @else
                            <div class="videoQuestions-block mb-3">
                                <div class=" mb-2 d-flex justify-content-between align-items-center">
                                    <h6>Language 1</h6>
                                    <a href="#" class="btn ta-btn-secondary btn-sm addVideo-btn">Add More</a>
                                </div>
                                <div class="row  AppendVideoHerer g-md-4 g-3">
                                    <div class=" col-sm-6">
                                        <select class="form-select dd-native-select" name="language[]" id="Language_1" aria-label="Default select example">
                                            <option > </option>
                                            @if($ResortLanguages->isNotEmpty())
                                                <optgroup label="Organization Languages">
                                                @foreach ($ResortLanguages as $l)
                                                <option value="{{$l->id}}">{{$l->name}}</option>
                                                @endforeach
                                                </optgroup>
                                            @endif
                                            @if(!empty($foreignLanguages))
                                                <optgroup label="Foreign Languages">
                                                @foreach ($foreignLanguages as $flKey => $flLabel)
                                                <option value="foreign_{{$flKey}}">{{$flLabel}}</option>
                                                @endforeach
                                                </optgroup>
                                            @endif
                                        </select>
                                        <div class="dd" data-target="#Language_1">
                                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                <span class="dd-lbl">Select Language</span>
                                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                            </button>
                                            <div class="dd-panel" role="listbox" aria-label="Language">
                                                <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a language…"></div>
                                                <div class="dd-scroll">
                                                    <div class="dd-item active" role="option" data-value=""><span class="dd-nm">Select Language</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                    @if($ResortLanguages->isNotEmpty())
                                                        @foreach ($ResortLanguages as $l)
                                                        <div class="dd-item" role="option" data-value="{{ $l->id }}"><span class="dd-nm">{{ $l->name }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                        @endforeach
                                                    @endif
                                                    @if(!empty($foreignLanguages))
                                                        @foreach ($foreignLanguages as $flKey => $flLabel)
                                                        <div class="dd-item" role="option" data-value="foreign_{{ $flKey }}"><span class="dd-nm">{{ $flLabel }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                        @endforeach
                                                    @endif
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class=" col-sm-6">
                                        <input type="text" class="form-control" placeholder="Question" name="VideoQuestion[]">
                                    </div>
                                </div>
                            </div>
                        @endif


                    </div>
                    @if(isset($iteration))
                        @php $iteration = $iteration;  @endphp
                    @else
                    @php $iteration = 1;  @endphp

                    @endif
                    <input type="hidden" id="increment" value="{{$iteration}}">
                        <input type="hidden" id="incrementVideo" value="2">

                        <div class="card-footer text-end">
                            <button type="submit" class="btn ta-btn-primary btn-sm">Submit</button>
                        </div>
                </div>
            </form>
        </div>
    </div>
@endsection

@section('import-css')
@include('resorts._dropdown_styles')
@include('resorts.talentacquisition._ta_buttons_v2_styles')
    <style>
        .talentAc-block .title h5{
            font-size: 14px;
            font-weight: 600;
            text-transform: uppercase;
        }
    </style>
@endsection
@section('import-scripts')

<script>
        $(document).ready(function() {
            $(document).on('change', '.ResortDivision', function() {
                let l_id = $(this).attr('data-id');


                        $.ajax({
                            url: "{{ route('resort.get.ResortDivision') }}",
                            type: "post",
                            data: {
                                division_id: $(this).val(),
                                "_token": "{{ csrf_token() }}",
                            },
                            success: function(data) {

                                // Clear the dropdown and add a placeholder option
                                $("#Department").html('<option value="">Select Department</option>');
                                window.wisdomDD.rebuild('#Department');
                                if(data.success == true) {
                                    let string='<option></option>';
                                    // Append new options
                                    $.each(data.data, function(key, value) {

                                        string+='<option value="'+value.id+'">'+value.name+'</option>';
                                    });

                                    $("#Department").html(string);
                                    window.wisdomDD.rebuild('#Department');

                                } else {
                                    let string='<option></option>';
                                }
                            },
                            error: function(response) {
                                toastr.error("Department Not Found", { positionClass: 'toast-bottom-right' });
                            }
                        });
            });

            $(document).on('change', '.Department', function() {
                var deptId = $(this).val();
                let currentDepartment = $(this).val();
                let isDuplicate = false;

                let string='<option></option>';
                $("#Position").html(string);
                window.wisdomDD.rebuild('#Position');
                    $.ajax({
                        url: "{{ route('resort.get.position') }}",
                        type: "post",
                        data: {
                            deptId: deptId,
                            "_token": "{{ csrf_token() }}"
                        },
                        success: function(data) {
                            // Clear the dropdown and add a placeholder option

                            if(data.success == true) {
                                // Append new options

                                $.each(data.data, function(key, value) {
                                    string+='<option value="'+value.id+'">'+value.position_title+'</option>';
                                });
                                $("#Position").html(string);
                                window.wisdomDD.rebuild('#Position');

                            }
                        },
                        error: function(response) {
                            toastr.error("Position Not Found", { positionClass: 'toast-bottom-right' });
                        }
                    });
            });

            $(document).on("click", ".AddMore", function() {
                var que_type = $(".que_type").val();
                var nos  =$("#increment").val();
                nos = parseInt(nos);
                if(nos == 1)
                {
                    nos=nos+1;
                }
                if(!isNaN(que_type))
                {
                    wisdomAlert({
                        type: 'error',
                        title: 'Error!',
                        text: 'Please Select Option Type'
                    })
                }
                else
                {
                    let appendstring='';
                    if(que_type=="text")
                    {
                        appendstring = `<div class="col-12 select_option select_text " data-id="${nos}">
                            <input type="text" class="form-control" placeholder="Question" name="AddQuestion[${nos}][]" fdprocessedid="bjkgk">
                        </div>`;
                    }
                    else if(que_type == "multiple")
                    {
                        appendstring =`<div class="col-12 select_option select_multiple" style="">
                                            <div class="row gx-md-4 gx-3 g-2">
                                                <div class="col-md-6">
                                                    <input type="text" class="form-control" placeholder="Question" name="AddQuestion[${nos}][]" fdprocessedid="bjkgk">
                                                </div>
                                                <div class="col-lg-5 col-md-4 col-sm-10">
                                                    <input type="number" class="form-control total-options" data-id="${nos}"
                                                    placeholder="Total option number">
                                                <ol class="listingNo-wrapper wrapper_${nos} mt-2 d-none"></ol>
                                                </div>
                                                <div class="col-lg-1 col-md-2 col-sm-2">
                                                    <input type="number" name="ans[]" required class="form-control total-options_${nos}"
                                                    placeholder="Ans No">
                                                </div>
                                            </div>
                                        </div>
                                       `;
                    }
                    else if(que_type =="Radio")
                    {
                        appendstring =`<div class="col-12 select_option select_multiple" style="">
                                            <div class="row gx-md-4 gx-3 g-2">
                                                <div class="col-md-6">
                                                    <input type="text" class="form-control" placeholder="Question" name="AddQuestion[${nos}][]" fdprocessedid="bjkgk">
                                                </div>
                                                <div class="col-lg-5 col-md-4 col-sm-10">
                                                    <input type="number" class="form-control total-options" data-id="${nos}"
                                                    placeholder="Total Radio option number" required>
                                                <ol class="listingNo-wrapper wrapper_${nos} mt-2 d-none"></ol>
                                                </div>
                                                <div class="col-lg-1 col-md-2 col-sm-2">
                                                    <input type="number" name="ans[]" required class="form-control total-options_${nos}"
                                                    placeholder="Ans No">
                                                </div>
                                            </div>
                                        </div>
                                       `;
                    }


                     $(".AppendHerer").append(` <div class="talentAc-block mb-3" id="remove_id_${nos}">
                                                    <div class="title mb-2">
                                                        <h5>QUESTION ${nos}</h5>
                                                        <button type="button" class="btn ta-btn-critical btn-sm remove-btn"  data-id="${nos}">Remove</button>
                                                    </div> ${appendstring}
                                                </div>`);
                            nos++
                            $("#increment").val(nos);
}

            });

            $(document).on("click",".remove-btn",function(suc){
                let id = $(this).data('id');

                    $("#remove_id_"+id).remove();
                        idnew = id - 1;
                        if(idnew == 0)
                        {
                            idnew = 1;
                        }

                    $(".que_type").val('').trigger('change');
                    $("#increment").val(idnew);
            });

            // video Question


            $('.videoQuestions-switch input').change(function () {
                if ($(this).is(':checked')) {
                    $('.videoQuestions-main').removeClass('d-none'); // Show the div
                } else {
                    $('.videoQuestions-main').addClass('d-none'); // Hide the div
                }
            });

            $(document).on('click', '.addVideo-btn', function (e) {
                e.preventDefault();

                var nos1  = $("#incrementVideo").val();
                nos1 = parseInt(nos1);
                if(nos1 == 1)
                {
                    nos1=nos1+1;
                }

                let AppendVideoHerer =`  <div class="videoQuestions-block mb-3" id="Video_remove_id_${nos1}">
                                            <div class=" mb-2 d-flex justify-content-between align-items-center">
                                            <h6>Language ${nos1}</h6>
                                                    <button type="button" class="btn ta-btn-critical removeVideo-btn btn-sm " data-id="${nos1}" >Remove</button>                                                </div>
                                                <div class="row   g-md-4 g-3">
                                                    <div class=" col-sm-6">
                                                        <select class="form-select dd-native-select" name="language[]" id="Language_${nos1}" aria-label="Default select example">
                                                            <option > </option>
                                                            @if($ResortLanguages->isNotEmpty())
                                                                <optgroup label="Organization Languages">
                                                                @foreach ($ResortLanguages as $l)
                                                                <option value="{{$l->id}}">{{$l->name}}</option>
                                                                @endforeach
                                                                </optgroup>
                                                            @endif
                                                            @if(!empty($foreignLanguages))
                                                                <optgroup label="Foreign Languages">
                                                                @foreach ($foreignLanguages as $flKey => $flLabel)
                                                                <option value="foreign_{{$flKey}}">{{$flLabel}}</option>
                                                                @endforeach
                                                                </optgroup>
                                                            @endif
                                                        </select>
                                                        <div class="dd" data-target="#Language_${nos1}">
                                                            <button type="button" class="dd-trigger" aria-haspopup="listbox" aria-expanded="false">
                                                                <span class="dd-lbl">Select Language</span>
                                                                <svg class="dd-chev" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                                                            </button>
                                                            <div class="dd-panel" role="listbox" aria-label="Language">
                                                                <div class="dd-search"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="M21 21l-4.3-4.3"/></svg><input type="text" placeholder="Find a language…"></div>
                                                                <div class="dd-scroll">
                                                                    <div class="dd-item active" role="option" data-value=""><span class="dd-nm">Select Language</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                                    @if($ResortLanguages->isNotEmpty())
                                                                        @foreach ($ResortLanguages as $l)
                                                                        <div class="dd-item" role="option" data-value="{{ $l->id }}"><span class="dd-nm">{{ $l->name }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                                        @endforeach
                                                                    @endif
                                                                    @if(!empty($foreignLanguages))
                                                                        @foreach ($foreignLanguages as $flKey => $flLabel)
                                                                        <div class="dd-item" role="option" data-value="foreign_{{ $flKey }}"><span class="dd-nm">{{ $flLabel }}</span><svg class="dd-tick" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M20 6L9 17l-5-5"/></svg></div>
                                                                        @endforeach
                                                                    @endif
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class=" col-sm-6">
                                                        <input type="text" class="form-control" placeholder="Question" name="VideoQuestion[]">
                                                    </div>
                                                </div>
                                            </div>
                                            </div>`;


                $('.videoQuestions-main').append(AppendVideoHerer);
                nos1++

                $("#incrementVideo").val(nos1);
            });
            // End of video question rado


            //  Valdiaton
            $('#StoreQuestionnaire').validate({
                rules: {
                    "ResortDivision[]": { required: true },
                    "Department[]": { required: true },
                    "Position[]": { required: true },
                    "AddQuestion[]": { required: true },
                    "que_type[]": { required: true },
                    "ans[]": { required: true },
                    // "VideoQuestion":{required:true},
                },
                messages: {
                    "ResortDivision[]": { required: "Please select at least one organization division." },
                    "Department[]": { required: "Please select at least one department." },
                    "Position[]": { required: "Please select at least one position." },
                    "AddQuestion[]": { required: "Please enter at least one question." },
                    "que_type[]": { required: "Please select question type." },
                    "ans[]": { required: "Please enter which option is correct." },

                    // "VideoQuestion":{required:"Please Select a video Qustion ."},
                },
                submitHandler: function(form) {
                    // Create FormData object
                    var formData = new FormData(form);


                    // Filter out null or empty values from 'AddQuestion' and 'ans' fields
                    var addQuestionValues = formData.getAll('AddQuestion[]').filter(value => value.trim() !== "");
                    var ansValues = formData.getAll('ans[]').filter(value => value.trim() !== "");

                    // Clear and re-append filtered values
                    formData.delete('AddQuestion[]');
                    formData.delete('ans[]');
                    addQuestionValues.forEach(value => formData.append('AddQuestion[]', value));
                    ansValues.forEach(value => formData.append('ans[]', value));

                    // Perform AJAX request
                    $.ajax({
                        url: "{{ route('resort.ta.update.Questionnaire') }}", // Ensure route is correct
                        type: "POST",
                        data: formData,
                        processData: false, // Important for FormData
                        contentType: false, // Important for FormData
                        success: function(response) {
                            if (response.success) {
                                toastr.success(response.msg, "Success", { positionClass: 'toast-bottom-right' });
                                $('#StoreQuestionnaire').get(0).reset();
                            } else {
                                toastr.error(response.msg, "Error", { positionClass: 'toast-bottom-right' });
                            }
                        }
                        // ,
                        // error: function(response) {
                        //     var errors = response.responseJSON;
                        //     var errs = '';
                        //     $.each(errors.errors, function(key, error) {
                        //         errs += error + '<br>';
                        //     });
                        //     toastr.error(errs, { positionClass: 'toast-bottom-right' });
                        // }
                    });
                },
                errorPlacement: function(error, element) {
                    // Correctly handle Select2 error placement
                    if (element.hasClass("select2-hidden-accessible")) {
                        error.insertAfter(element.next('.select2')); // Adjust this line
                    } else {
                        error.insertAfter(element);
                    }
                },
                highlight: function(element) {
                    // Highlight the Select2 elements properly
                    if ($(element).hasClass("select2-hidden-accessible")) {
                        $(element).next('.select2').find('.select2-selection').addClass('is-invalid');
                    } else {
                        $(element).addClass('is-invalid');
                    }
                },
                unhighlight: function(element) {
                    // Remove highlight from Select2 elements
                    if ($(element).hasClass("select2-hidden-accessible")) {
                        $(element).next('.select2').find('.select2-selection').removeClass('is-invalid');
                    } else {
                        $(element).removeClass('is-invalid');
                    }
                }
            });

        });

        $(document).on('input', '.total-options', function () {

            const location_id = $(this).data('id');
            var que_type = $(".que_type").val();
            const olElement = $(this).next('.wrapper_'+location_id);
            const totalOptions = parseInt($(this).val());
            var que_type = $(".que_type").val();

            if (!isNaN(totalOptions) && totalOptions > 0) {
                olElement.removeClass('d-none').empty();

                if(que_type=="Radio")
                {
                    for (let i = 0; i < totalOptions; i++)
                    {
                        const li = $('<li>');
                        const input = $('<input>', {
                            type: 'text',
                            class: 'form-control',
                            name:`RadioOption[${location_id}][]`,
                            placeholder: `Radio Option ${i + 1}`
                        });
                        li.append(input);
                        olElement.append(li);
                    }
                }
                if (que_type=="multiple")
                {
                    for (let i = 0; i < totalOptions; i++)
                    {
                        const li = $('<li>');
                        const input = $('<input>', {
                            type: 'text',
                            class: 'form-control',
                            name:`CheckBoxOption[${location_id}][]`,
                            placeholder: `Check Box  Option ${i + 1}`
                        });
                        li.append(input);
                        olElement.append(li);
                    }
                }

                } else {
                    olElement.addClass('d-none').empty();
                }
        });

            $(document).on("click",".removeVideo-btn",function(suc){
                let id = $(this).data('id');

                    $("#Video_remove_id_"+id).remove();
                    idnew1 = id - 1;
                    if(idnew1 == 0)
                    {
                        idnew1 = 1;
                    }

                    $(".que_type").val('').trigger('change');
                    $("#incrementVideo").val(idnew1);
            });

</script>
@include('resorts._dropdown_script')
@endsection

