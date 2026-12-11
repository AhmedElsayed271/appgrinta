<?php
namespace App\Traits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

//use Spatie\Fractal\Fractal;

trait CustomResponser
{
    private function successResponse($data,$code): JsonResponse
    {
        $data=(object)$data;
        $sort=request()->has('sort')?request()->input('sort'):['field'=>'id','sort'=>'desc'];
        $pagination=request()->has('pagination')? request()->input('pagination'):[];
        $page=$pagination['page']??LengthAwarePaginator::resolveCurrentPage();
        $perPage=$pagination['perpage']??5;
        $meta=collect(
            (object)['meta' => (object)['page'=>(int)$page,'pages'=>(int)$data->lastPage(),'perpage'=>(int)$perPage,'total'=>(int)$data->total(),'sort'=>$sort['sort'],'field'=>$sort['field']]]
        );
        $data= $meta->merge($data);

        return response()->json($data,$code);
    }
    protected  function errorResponse($message,$code): JsonResponse
    {
        return response()->json(['error'=>$message,'code'=>$code],$code);
    }
    protected function showAll(Collection $collection,$notIn=[],$code=200): JsonResponse
    {
//        if ($collection->isEmpty()){
//            return $this->successResponse(['data'=>$collection],200);
//        }
//        $transformer=$collection->first()->transformer;
        $collection=$this->filterData($collection,$notIn);
//        dd($collection);
        $collection=$this->sortData($collection);
        $collection=$this->paginate($collection);
//        $collection=$this->transformData($collection,$transformer);
        $collection=$this->cacheResponse($collection);

        return $this->successResponse($collection,200);
    }

    protected function showAllWithoutPagination(Collection $collection,$notIn=[]){
        $collection=$this->filterData($collection,$notIn);
        $collection=$this->sortData($collection);
        return $this->cacheResponse($collection);
    }

    protected function showAllQuery(Builder $query, $notIn = [], $code = 200, array $visible = [], array $load = []): JsonResponse
    {
        $query = $this->filterQuery($query, $notIn);
        $query = $this->sortQuery($query);
        $pagination = request()->has('pagination') ? request()->input('pagination') : [];
        $page = (int) ($pagination['page'] ?? LengthAwarePaginator::resolveCurrentPage());
        $perPage = (int) ($pagination['perpage'] ?? 5);
        $perPage = max(1, min(100, $perPage));
        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $paginator->appends(request()->all());
        if (!empty($load)) {
            $paginator->getCollection()->load($load);
        }
        if (!empty($visible)) {
            $paginator->getCollection()->each->makeVisible($visible);
        }
        $paginator = $this->cacheResponse($paginator);
        return $this->successResponse($paginator, $code);
    }

    protected function filterQuery(Builder $query, $notIn = []): Builder
    {
        if (is_array(request()->input('query'))) {
            $search = request()->input('query');
            if (array_key_exists('season', $search)) {
                unset($search['season']);
            }
            foreach ($search as $field => $value) {
                if (!is_string($field) || !preg_match('/^[A-Za-z0-9_\\.]+$/', $field)) {
                    continue;
                }
                if ($field === 'generalSearch' || in_array($field, $notIn)) {
                    continue;
                }
                if ($value === null || $value === '' || $value === 'null') {
                    $query->where($field, null);
                } else {
                    $query->where($field, $value);
                }
            }
        }
        return $query;
    }

    protected function sortQuery(Builder $query): Builder
    {
        $sort = request()->has('sort') ? request()->input('sort') : ['field' => 'id', 'sort' => 'desc'];
        $field = is_array($sort) ? ($sort['field'] ?? 'id') : 'id';
        $direction = is_array($sort) && strtolower((string) ($sort['sort'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        if (!is_string($field) || !preg_match('/^[A-Za-z0-9_\\.]+$/', $field)) {
            $field = 'id';
        }
        return $query->orderBy($field, $direction);
    }
    protected function showOne(Model $model,$code=200): JsonResponse
    {
//        $transformer=$model->transformer;
//        $model=$this->transformData($model,$transformer);
        return $this->successResponse($model,200);
    }
    protected function showMessage($message,$code=200): JsonResponse
    {
        return $this->successResponse(['data'=>$message],200);
    }

    protected function filterData(Collection $collection,$notIn): Collection
    {
        if (is_array(request()->input('query')))
        {
            $search = request()->input('query');
            if (array_key_exists('season', $search) == true) {
                unset($search['season']);
            }
            foreach ($search as $query => $value){
                if (isset($query,$value) && $value != '' && $query != 'generalSearch' && !in_array($query,$notIn)){
                    $collection=$collection->where($query,$value);
                }
                if ($value==null || $value == '' || $value == 'null'){
                    $collection=$collection->where($query,null);
                }
            }
        }
        return $collection;
    }

    protected function paginate(Collection $collection): LengthAwarePaginator
    {

//        $rules=[
//            'per_page'=>'integer|min:2|max:50'
//        ];
        $pagination=request()->has('pagination')? request()->input('pagination'):[];
//        Validator::validate(request()->all(),$rules);
        $page=$pagination['page']??LengthAwarePaginator::resolveCurrentPage();
        $perPage=$pagination['perpage']??5;
        $result=$collection->slice(($page - 1) * $perPage,$perPage)->values();
        $paginated=new LengthAwarePaginator($result,$collection->count(),$perPage,$page,  [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
        $paginated->appends(request()->all());
        return $paginated;
    }


    protected function sortData(Collection $collection): Collection
    {
        $sort=request()->has('sort')?request()->input('sort'):['field'=>'id','sort'=>'desc'];
        if (request()->has('sort')){
//            $attribute=$transformer::originalAttribute(request()->sort_by);//,[],$sort['sort'] == 'desc'
            if ($sort['sort'] == 'desc'){
                $collection=$collection->sortByDesc($sort['field']);
            }else{
                $collection=$collection->sortBy($sort['field']);
            }
        }
        return $collection;
    }

//    protected function transformData($data,$transformer): Fractal
//    {
//        return fractal($data,new $transformer);
//    }

    protected function cacheResponse($data)
    {
        $url=request()->url();
        $queryParams=request()->query();

        ksort($queryParams);
        $queryString=http_build_query($queryParams);
        $fullUrl="{$url}?{$queryString}";

        return Cache::remember($fullUrl,30/60, static function () use ($data){
            return $data;
        });
    }


    //Search Before show
    protected function search( Builder $model,$searchFields,$search): Builder //: \Illuminate\Database\Eloquent\Builder
    {
        if ($search != null && $search != '')
        {
            $i=0;
            foreach ($searchFields as $key => $field){
                if (is_numeric($key)){
                    $model =
                        ($i === 0 ) ?
                            $model->where($field,'like','%'.$search.'%')
                            :
                            $model->orWhere($field,'like','%'.$search.'%');
                }
                else{
                    $j=0;
                    foreach ($field as $item)
                    {
                        $model =
                            ($j === 0 ) ?
                                $model->whereTranslationLike($item,'%'.$search.'%')
                                :
                                $model->orWhereTranslationLike($item,'%'.$search.'%');

                        $j++;
                    }
                }

                $i++;
            }
        }
        return $model;
    }
}
